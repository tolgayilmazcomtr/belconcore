<?php

namespace App\Http\Controllers;

use App\Http\Resources\ActivityResource;
use App\Http\Resources\LeadResource;
use App\Models\Activity;
use App\Models\Lead;
use App\Models\LeadStatusHistory;
use App\Models\Offer;
use App\Models\Project;
use App\Observers\LeadObserver;
use App\Services\Crm\CustomerMatcher;
use App\Services\Crm\LeadQuery;
use App\Services\Crm\LeadTransferService;
use App\Services\Crm\Sheet\SheetImporter;
use App\Services\Crm\Outcome;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LeadController extends Controller
{
    private const LIST_RELATIONS = ['customer', 'assignee:id,name,email', 'unit', 'transferredFrom:id,name'];

    /**
     * Sayfalı ve filtreli lead listesi. Filtreler için bkz. LeadQuery::apply.
     * per_page varsayılan 50, üst sınır 5000 (eski dashboard/rapor ekranları için).
     */
    public function index(Request $request)
    {
        $query = Lead::query()->with(self::LIST_RELATIONS)->withCount('activities');
        LeadQuery::apply($query, $request);
        LeadQuery::sort($query, $request->query('sort'));

        return LeadResource::collection($query->paginate($this->perPage($request, 50, 5000)));
    }

    /**
     * Kanban: her durum için toplam sayı, tahmini değer ve ilk N kart.
     */
    public function board(Request $request)
    {
        $limit = $this->perPage($request, 30, 200);

        $countsQuery = Lead::query();
        LeadQuery::apply($countsQuery, $request, false);
        $counts = $countsQuery->selectRaw('status, COUNT(*) as c, COALESCE(SUM(expected_value),0) as v')
            ->groupBy('status')->get()->keyBy('status');

        $columns = [];
        foreach (Lead::STATUSES as $status) {
            $q = Lead::query()->with(self::LIST_RELATIONS)->withCount('activities')->where('status', $status);
            LeadQuery::apply($q, $request, false);
            $this->boardOrder($q);
            $columns[] = [
                'status'      => $status,
                'count'       => (int) ($counts[$status]->c ?? 0),
                'total_value' => (float) ($counts[$status]->v ?? 0),
                'leads'       => LeadResource::collection($q->limit($limit)->get()),
            ];
        }

        return response()->json(['data' => $columns]);
    }

    /** Kanban sütunu içinde "daha fazla yükle" */
    public function boardColumn(Request $request, string $status)
    {
        abort_unless(in_array($status, Lead::STATUSES, true), 404);
        $q = Lead::query()->with(self::LIST_RELATIONS)->withCount('activities')->where('status', $status);
        LeadQuery::apply($q, $request, false);
        $this->boardOrder($q);

        return LeadResource::collection($q->paginate($this->perPage($request, 30, 200)));
    }

    private function boardOrder($q): void
    {
        $q->orderByRaw("CASE priority WHEN 'high' THEN 0 WHEN 'normal' THEN 1 ELSE 2 END")
          ->orderByRaw('CASE WHEN submitted_at IS NULL THEN 1 ELSE 0 END')
          ->orderByDesc('submitted_at')
          ->orderByDesc('id');
    }

    /**
     * Bu projede lead atanabilecek kullanıcılar (projeye atanmış kullanıcılar + yöneticiler).
     */
    public function assignees(Request $request)
    {
        $projectId = $this->projectId($request);
        $users = \App\Models\User::query()
            ->where(fn($q) => $q
                ->whereHas('projects', fn($p) => $p->where('projects.id', $projectId))
                ->orWhereHas('roles', fn($r) => $r->where('name', 'Admin')))
            ->orderBy('name')
            ->get(['id', 'name', 'email']);

        return response()->json(['data' => $users]);
    }

    /**
     * Sayaçlar: durum dağılımı, aranmamış yeniler, bugünkü / gecikmiş takipler, high intent bekleyenler.
     */
    public function stats(Request $request)
    {
        $base = function () use ($request) {
            $q = Lead::query();
            LeadQuery::apply($q, $request, false);
            return $q;
        };
        $now = now();
        $open = fn($q) => $q->whereNotIn('status', Lead::CLOSED_STATUSES);

        $byStatus = $base()->selectRaw('status, COUNT(*) as c')->groupBy('status')->pluck('c', 'status')
            ->map(fn($v) => (int) $v);
        $total = (int) $byStatus->sum();

        return response()->json(['data' => [
            'total'                   => $total,
            'by_status'               => collect(Lead::STATUSES)->mapWithKeys(fn($s) => [$s => $byStatus[$s] ?? 0]),
            'open'                    => $open($base())->count(),
            'uncontacted'             => $base()->where('status', 'new')->where('contact_attempts', 0)->count(),
            'high_intent_uncontacted' => $base()->where('status', 'new')->where('contact_attempts', 0)->where('priority', 'high')->count(),
            'follow_up_today'         => $open($base())->whereBetween('next_follow_up_at', [$now->copy()->startOfDay(), $now->copy()->endOfDay()])->count(),
            'follow_up_overdue'       => $open($base())->where('next_follow_up_at', '<', $now)->count(),
            'new_this_week'           => $base()->where('submitted_at', '>=', $now->copy()->startOfWeek())->count(),
            'mine_open'               => $open($base())->where('assigned_to', $request->user()->id)->count(),
            'unassigned_open'         => $open($base())->whereNull('assigned_to')->count(),
        ]]);
    }

    public function store(Request $request, CustomerMatcher $matcher)
    {
        $data = $request->validate($this->rules(true));

        $data['project_id'] = $data['active_project_id'];
        unset($data['active_project_id']);

        // Müşteri seçilmeden telefon/e-posta girildiyse mevcut müşteriyle eşle veya oluştur
        if (empty($data['customer_id']) && (!empty($data['phone']) || !empty($data['email']))) {
            [$customer] = $matcher->findOrCreate($data['project_id'], $data['full_name'] ?? $data['title'], $data['phone'] ?? null, $data['email'] ?? null, 'manual');
            $data['customer_id'] = $customer->id;
        }
        $data['submitted_at'] = $data['submitted_at'] ?? now();

        $lead = Lead::create($data);
        $lead->load(self::LIST_RELATIONS);

        return new LeadResource($lead);
    }

    /**
     * Dış CRM'den (Başak CRM kanban export'u) toplu fırsat aktarımı.
     * Müşteriler telefon/e-posta üzerinden eşleştirilir (yoksa oluşturulur),
     * aynı başlıklı mevcut fırsatlar atlanır, not/yorumlar aktivite olarak eklenir.
     */
    public function import(Request $request)
    {
        $data = $request->validate([
            'rows'                  => 'required|array|min:1|max:2000',
            'rows.*.title'          => 'required|string|max:255',
            'rows.*.customer_name'  => 'nullable|string|max:255',
            'rows.*.phone'          => 'nullable|string|max:50',
            'rows.*.email'          => 'nullable|string|max:255',
            'rows.*.status'         => 'nullable|string|' . Lead::statusRule(),
            'rows.*.stage_label'    => 'nullable|string|max:255',
            'rows.*.expected_value' => 'nullable|numeric',
            'rows.*.source'         => 'nullable|string|max:255',
            'rows.*.notes'          => 'nullable|string|max:20000',
            'rows.*.comments'       => 'nullable|string|max:40000',
            'rows.*.created_date'   => 'nullable|date',
        ]);

        $projectId = $request->active_project_id;
        $userId = $request->user()->id;

        $normalizePhone = function (?string $phone): ?string {
            if (!$phone) return null;
            $digits = preg_replace('/\D+/', '', $phone);
            if ($digits === '') return null;
            return strlen($digits) > 10 ? substr($digits, -10) : $digits;
        };

        $summary = [
            'leads_created'      => 0,
            'leads_skipped'      => 0,
            'customers_created'  => 0,
            'customers_matched'  => 0,
        ];

        \Illuminate\Support\Facades\DB::transaction(function () use ($data, $projectId, $userId, $normalizePhone, &$summary) {
            // Mevcut müşterileri bir kez çek, telefon/e-posta index'i kur
            $customers = \App\Models\Customer::where('project_id', $projectId)->get();
            $byPhone = [];
            $byEmail = [];
            foreach ($customers as $c) {
                if ($p = $normalizePhone($c->phone)) $byPhone[$p] = $c->id;
                if ($c->email) $byEmail[mb_strtolower(trim($c->email))] = $c->id;
            }

            $existingLeadTitles = Lead::where('project_id', $projectId)
                ->get(['title', 'customer_id'])
                ->map(fn($l) => mb_strtolower(trim($l->title)) . '|' . ($l->customer_id ?? ''))
                ->flip();

            foreach ($data['rows'] as $row) {
                $phoneKey = $normalizePhone($row['phone'] ?? null);
                $emailKey = isset($row['email']) && $row['email'] ? mb_strtolower(trim($row['email'])) : null;

                // ── Müşteri eşleştir / oluştur ──
                $customerId = null;
                if ($phoneKey && isset($byPhone[$phoneKey])) {
                    $customerId = $byPhone[$phoneKey];
                    $summary['customers_matched']++;
                } elseif ($emailKey && isset($byEmail[$emailKey])) {
                    $customerId = $byEmail[$emailKey];
                    $summary['customers_matched']++;
                } elseif (!empty($row['customer_name']) || $phoneKey || $emailKey) {
                    $nameParts = preg_split('/\s+/', trim($row['customer_name'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                    $lastName = count($nameParts) > 1 ? array_pop($nameParts) : null;
                    $firstName = count($nameParts) > 0 ? implode(' ', $nameParts) : ($row['customer_name'] ?? 'İsimsiz');

                    $customer = \App\Models\Customer::create([
                        'project_id' => $projectId,
                        'type'       => 'individual',
                        'first_name' => $firstName,
                        'last_name'  => $lastName,
                        'phone'      => $row['phone'] ?? null,
                        'email'      => $row['email'] ?? null,
                    ]);
                    $customerId = $customer->id;
                    $summary['customers_created']++;
                    if ($phoneKey) $byPhone[$phoneKey] = $customerId;
                    if ($emailKey) $byEmail[$emailKey] = $customerId;
                }

                // ── Aynı fırsat daha önce aktarıldıysa atla ──
                $leadKey = mb_strtolower(trim($row['title'])) . '|' . ($customerId ?? '');
                if (isset($existingLeadTitles[$leadKey])) {
                    $summary['leads_skipped']++;
                    continue;
                }

                $lead = new Lead([
                    'project_id'     => $projectId,
                    'customer_id'    => $customerId,
                    'title'          => $row['title'],
                    'status'         => $row['status'] ?? 'new',
                    'source'         => $row['source'] ?? 'Başak CRM',
                    'expected_value' => $row['expected_value'] ?? null,
                    'description'    => !empty($row['stage_label']) ? 'Başak CRM aşaması: ' . $row['stage_label'] : null,
                    'external_source' => 'basak',
                    'full_name'      => $row['customer_name'] ?? null,
                    'phone'          => $row['phone'] ?? null,
                    'email'          => $row['email'] ?? null,
                    'submitted_at'   => $row['created_date'] ?? now(),
                ]);
                if (!empty($row['created_date'])) {
                    $lead->created_at = $row['created_date'];
                }
                $lead->save();
                $existingLeadTitles[$leadKey] = true;
                $summary['leads_created']++;

                // ── Not ve yorumları aktivite olarak taşı ──
                foreach ([['Başak CRM Notu', $row['notes'] ?? null], ['Başak CRM Yorumları', $row['comments'] ?? null]] as [$subject, $body]) {
                    if ($body === null || trim((string) $body) === '') continue;
                    \App\Models\Activity::create([
                        'project_id'   => $projectId,
                        'lead_id'      => $lead->id,
                        'user_id'      => $userId,
                        'type'         => 'note',
                        'subject'      => $subject,
                        'notes'        => $body,
                        'is_completed' => true,
                        'source'       => 'basak',
                    ]);
                }
            }
        });

        return response()->json([
            'message' => "{$summary['leads_created']} fırsat aktarıldı.",
            'summary' => $summary,
        ]);
    }

    public function show(Lead $lead)
    {
        $lead->load(['customer', 'assignee', 'unit', 'activities.user', 'offers']);
        return new LeadResource($lead);
    }

    public function update(Request $request, Lead $lead)
    {
        $data = $request->validate($this->rules(false));

        if (isset($data['active_project_id'])) {
            $data['project_id'] = $data['active_project_id'];
            unset($data['active_project_id']);
        }

        $lead->update($data);
        $lead->load(self::LIST_RELATIONS);

        return new LeadResource($lead);
    }

    public function updateStatus(Request $request, Lead $lead)
    {
        $data = $request->validate([
            'status'      => 'required|string|' . Lead::statusRule(),
            'note'        => 'nullable|string|max:2000',
            'lost_reason' => 'nullable|string|max:255',
        ]);

        LeadObserver::$pendingNote = $data['note'] ?? null;
        $lead->status = $data['status'];
        if (!empty($data['lost_reason'])) $lead->lost_reason = $data['lost_reason'];
        $lead->save();

        return response()->json(['message' => 'Durum güncellendi.', 'data' => new LeadResource($lead)]);
    }

    /**
     * Tek istekte arama/temas kaydı: aktivite + deneme sayısı + son sonuç + takip tarihi + (önerilen) durum.
     */
    public function logCall(Request $request, Lead $lead)
    {
        $data = $request->validate([
            'outcome'           => 'required|string|in:' . implode(',', Outcome::keys()),
            'note'              => 'nullable|string|max:5000',
            'channel'           => 'nullable|string|in:' . implode(',', Activity::CHANNELS),
            'next_follow_up_at' => 'nullable|date',
            'clear_follow_up'   => 'nullable|boolean',
            'new_status'        => 'nullable|string|' . Lead::statusRule(),
            'lost_reason'       => 'nullable|string|max:255',
            'duration_sec'      => 'nullable|integer|min:0',
        ]);

        $channel = $data['channel'] ?? 'phone';

        $activity = DB::transaction(function () use ($lead, $data, $channel, $request) {
            $now = now();
            $activity = Activity::create([
                'project_id'   => $lead->project_id,
                'lead_id'      => $lead->id,
                'user_id'      => $request->user()->id,
                'type'         => $channel === 'whatsapp' ? 'whatsapp' : ($channel === 'visit' ? 'visit' : 'call'),
                'subject'      => Outcome::LABELS[$data['outcome']],
                'notes'        => $data['note'] ?? null,
                'outcome'      => $data['outcome'],
                'channel'      => $channel,
                'duration_sec' => $data['duration_sec'] ?? null,
                'occurred_at'  => $now,
                'is_completed' => true,
            ]);

            $lead->contact_attempts = (int) $lead->contact_attempts + 1;
            $lead->last_contact_at = $now;
            $lead->first_contact_at = $lead->first_contact_at ?? $now;
            $lead->last_outcome = $data['outcome'];

            if (!empty($data['next_follow_up_at'])) {
                $lead->next_follow_up_at = $data['next_follow_up_at'];
            } elseif (!empty($data['clear_follow_up'])) {
                $lead->next_follow_up_at = null;
            }

            $newStatus = $data['new_status']
                ?? Outcome::suggestStatus($data['outcome'], $lead->status, !empty($data['next_follow_up_at']));
            if ($newStatus && $newStatus !== $lead->status) {
                LeadObserver::$pendingNote = Outcome::LABELS[$data['outcome']] . (isset($data['note']) ? ': ' . $data['note'] : '');
                $lead->status = $newStatus;
            }
            if ($lead->status === 'lost' && !$lead->lost_reason) {
                $lead->lost_reason = $data['lost_reason'] ?? ($data['outcome'] === 'not_interested' ? 'İlgilenmiyor' : null);
            } elseif (!empty($data['lost_reason'])) {
                $lead->lost_reason = $data['lost_reason'];
            }
            // Kapanan lead'in bekleyen takibi kalmaz
            if ($lead->isClosed()) $lead->next_follow_up_at = null;

            $lead->save();
            return $activity;
        });

        $lead->load(self::LIST_RELATIONS);
        $activity->load('user');

        return response()->json([
            'message'  => 'Görüşme kaydedildi.',
            'data'     => new LeadResource($lead),
            'activity' => new ActivityResource($activity),
        ]);
    }

    /**
     * WhatsApp mesajı açıldı/gönderildi kaydı: zaman çizelgesine düşer, temas sayılır. Durum değiştirmez.
     */
    public function logWhatsapp(Request $request, Lead $lead)
    {
        $data = $request->validate([
            'message'     => 'required|string|max:4000',
            'template_id' => 'nullable|integer',
            'title'       => 'nullable|string|max:100',
        ]);
        $now = now();
        $activity = Activity::create([
            'project_id'   => $lead->project_id,
            'lead_id'      => $lead->id,
            'user_id'      => $request->user()->id,
            'type'         => 'whatsapp',
            'channel'      => 'whatsapp',
            'subject'      => 'WhatsApp mesajı' . (!empty($data['title']) ? ': ' . $data['title'] : ''),
            'notes'        => $data['message'],
            'occurred_at'  => $now,
            'is_completed' => true,
        ]);
        $lead->last_contact_at = $now;
        $lead->first_contact_at ??= $now;
        $lead->save();

        return response()->json(['data' => new ActivityResource($activity->load('user'))], 201);
    }

    /**
     * Toplu işlem: ata / durum / etiket ekle / etiket kaldır / takip tarihi / sil.
     */
    public function bulk(Request $request)
    {
        $data = $request->validate([
            'ids'     => 'required|array|min:1|max:2000',
            'ids.*'   => 'integer',
            'action'  => 'required|string|in:assign,status,tag,untag,follow_up,delete',
            'payload' => 'nullable|array',
        ]);

        $leads = Lead::query()->whereIn('id', $data['ids'])->get();
        $p = $data['payload'] ?? [];

        if ($data['action'] === 'delete' && !$request->user()->hasRole('Admin')) {
            return response()->json(['message' => 'Toplu silme yalnızca yöneticiler içindir.'], 403);
        }
        if ($data['action'] === 'assign') {
            $request->validate(['payload.assigned_to' => 'nullable|exists:users,id']);
        }
        if ($data['action'] === 'status') {
            $request->validate(['payload.status' => 'required|string|' . Lead::statusRule()]);
        }
        if (in_array($data['action'], ['tag', 'untag'], true)) {
            $request->validate(['payload.tag' => 'required|string|max:50']);
        }
        if ($data['action'] === 'follow_up') {
            $request->validate(['payload.next_follow_up_at' => 'nullable|date']);
        }

        DB::transaction(function () use ($leads, $data, $p) {
            foreach ($leads as $lead) {
                switch ($data['action']) {
                    case 'assign':
                        $lead->assigned_to = $p['assigned_to'] ?? null;
                        break;
                    case 'status':
                        $lead->status = $p['status'];
                        if (!empty($p['lost_reason'])) $lead->lost_reason = $p['lost_reason'];
                        break;
                    case 'tag':
                        $lead->tags = array_values(array_unique(array_merge($lead->tags ?? [], [trim($p['tag'])])));
                        break;
                    case 'untag':
                        $lead->tags = array_values(array_diff($lead->tags ?? [], [trim($p['tag'])]));
                        break;
                    case 'follow_up':
                        $lead->next_follow_up_at = $p['next_follow_up_at'] ?? null;
                        break;
                    case 'delete':
                        $lead->delete();
                        continue 2;
                }
                $lead->save();
            }
        });

        return response()->json(['message' => "{$leads->count()} kayıt güncellendi.", 'affected' => $leads->count()]);
    }

    /**
     * İki lead'i birleştirir: $other'ın aktiviteleri, teklifleri ve durum geçmişi $lead'e taşınır, $other silinir.
     */
    public function merge(Request $request, Lead $lead, Lead $other)
    {
        abort_if($lead->id === $other->id, 422, 'Aynı kayıt birleştirilemez.');

        DB::transaction(function () use ($lead, $other, $request) {
            Activity::withoutGlobalScopes()->where('lead_id', $other->id)->update(['lead_id' => $lead->id]);
            Offer::withoutGlobalScopes()->where('lead_id', $other->id)->update(['lead_id' => $lead->id]);
            LeadStatusHistory::where('lead_id', $other->id)->update(['lead_id' => $lead->id]);
            Lead::withoutGlobalScopes()->where('is_duplicate_of', $other->id)->update(['is_duplicate_of' => $lead->id]);

            foreach (['customer_id', 'unit_id', 'full_name', 'phone', 'email', 'platform', 'campaign_id', 'campaign_name',
                      'adset_id', 'adset_name', 'ad_id', 'ad_name', 'form_id', 'form_name', 'purpose', 'contact_preference',
                      'form_answers', 'expected_value', 'assigned_to', 'last_outcome', 'lost_reason', 'next_follow_up_at',
                      'first_contact_at', 'description'] as $f) {
                if (($lead->{$f} === null || $lead->{$f} === '') && $other->{$f} !== null && $other->{$f} !== '') {
                    $lead->{$f} = $other->{$f};
                }
            }
            if (!$lead->external_id && $other->external_id) {
                $lead->external_source = $other->external_source;
                $lead->external_id = $other->external_id;
                // external_id unique kısıtı: önce diğer kayıttan boşalt
                $other->forceFill(['external_id' => null])->saveQuietly();
            }
            $lead->contact_attempts = (int) $lead->contact_attempts + (int) $other->contact_attempts;
            $lead->tags = array_values(array_unique(array_merge($lead->tags ?? [], $other->tags ?? []))) ?: null;
            if ($other->priority === 'high') $lead->priority = 'high';
            if ($other->submitted_at && (!$lead->submitted_at || $other->submitted_at->lt($lead->submitted_at))) {
                $lead->submitted_at = $other->submitted_at;
            }
            $lead->save();

            Activity::create([
                'project_id'   => $lead->project_id,
                'lead_id'      => $lead->id,
                'user_id'      => $request->user()->id,
                'type'         => 'system',
                'subject'      => 'Kayıt birleştirildi',
                'notes'        => "#{$other->id} \"{$other->title}\" bu kayda birleştirildi.",
                'occurred_at'  => now(),
                'is_completed' => true,
                'source'       => 'system',
            ]);

            $other->delete();
        });

        $lead->load(self::LIST_RELATIONS);
        return new LeadResource($lead);
    }

    /**
     * Meta Lead Ads / Google Sheet aktarımı (yol haritası Faz 2). Önce dry_run=1 ile rapor alınır, sonra gerçek aktarım.
     * source=sheet: ayarlı Google Sheet indirilir; source=csv: istemcinin gönderdiği CSV metni kullanılır.
     */
    public function importSheet(Request $request)
    {
        $u = $request->user();
        $allowed = $u->hasAnyRole(['Admin', 'Project Manager']) || $u->checkPermissionTo('module.settings');
        abort_unless($allowed, 403, 'Lead aktarımı için yönetici, proje yöneticisi veya Sistem Ayarları yetkisi gerekir.');

        $data = $request->validate([
            'source'  => 'required|in:sheet,csv',
            'csv'     => 'required_if:source,csv|nullable|string|max:20000000',
            'sheet'   => 'nullable|string|max:500',
            'dry_run' => 'nullable|boolean',
            'assign'  => 'nullable|boolean',
            'replace' => 'nullable|boolean',
            'confirm' => 'nullable|string',
            'assume_contacted_before_notes' => 'nullable|boolean',
            'notes_started_at' => 'nullable|date',
        ]);

        $replace = (bool) ($data['replace'] ?? false);
        $dryRun = (bool) ($data['dry_run'] ?? true);
        if ($replace && !$u->hasRole('Admin')) {
            return response()->json(['message' => 'Mevcut lead\'leri silerek aktarım yalnızca yöneticiler içindir.'], 403);
        }
        if ($replace && !$dryRun && ($data['confirm'] ?? '') !== 'SİL') {
            return response()->json(['message' => 'Silmeyi onaylamak için SİL yazın.'], 422);
        }

        if ($data['source'] === 'sheet' && empty($data['sheet']) && !config('crm.sheet_id')) {
            return response()->json(['message' => 'Sunucuda CRM_SHEET_ID ortam değişkeni tanımlı değil.'], 422);
        }

        $projectId = (int) $this->projectId($request);
        $jobId = (string) \Illuminate\Support\Str::uuid();
        $csvPath = null;
        if ($data['source'] === 'csv') {
            $csvPath = "imports/upload-{$jobId}.csv";
            \Illuminate\Support\Facades\Storage::disk('local')->put($csvPath, $data['csv']);
        }

        \App\Jobs\ImportSheetJob::setStatus($jobId, [
            'status' => 'queued', 'project_id' => $projectId, 'dry_run' => $dryRun,
            'replace' => $replace, 'user_id' => $u->id, 'created_at' => now()->toIso8601String(),
        ]);

        // Yanıt gönderildikten sonra aynı süreçte çalışır: uzun aktarım proxy zaman aşımına takılmaz
        \App\Jobs\ImportSheetJob::dispatchAfterResponse($jobId, $projectId, [
            'source'           => $data['source'],
            'csv_path'         => $csvPath,
            'sheet'            => $data['sheet'] ?? null,
            'dry_run'          => $dryRun,
            'assign'           => (bool) ($data['assign'] ?? false),
            'replace'          => $replace,
            'user_id'          => $u->id,
            'assume'           => (bool) ($data['assume_contacted_before_notes'] ?? true),
            'notes_started_at' => $data['notes_started_at'] ?? null,
        ]);

        return response()->json(['job_id' => $jobId, 'status' => 'queued'], 202);
    }

    /** Aktarım işinin durumu: queued | running | done | failed (+ ilerleme ve rapor) */
    public function importSheetStatus(Request $request, string $jobId)
    {
        $st = \App\Models\Setting::get(\App\Jobs\ImportSheetJob::statusKey($jobId));
        if (!$st || (int) ($st['project_id'] ?? 0) !== (int) $this->projectId($request)) {
            return response()->json(['message' => 'Aktarım bulunamadı.'], 404);
        }
        if (in_array($st['status'], ['queued', 'running'], true)) {
            $st = array_merge($st, \Illuminate\Support\Facades\Cache::get(\App\Jobs\ImportSheetJob::progressKey($jobId), []));
        }
        // Takılmış iş: 30 dakikadır güncellenmediyse başarısız say
        if (in_array($st['status'], ['queued', 'running'], true) && isset($st['updated_at'])
            && \Carbon\Carbon::parse($st['updated_at'])->lt(now()->subMinutes(30))) {
            $st['status'] = 'failed';
            $st['error'] = 'Aktarım yanıt vermiyor (30 dakikadır ilerleme yok).';
        }
        return response()->json(['data' => $st]);
    }

    /**
     * Otomatik Sheet senkronunun durumu (aktarım penceresinde gösterilir).
     */
    public function sheetSyncStatus(Request $request)
    {
        $projectId = \App\Models\Setting::get('crm.sheet_project_id') ?? config('crm.sheet_project_id');
        return response()->json(['data' => [
            'configured'         => (bool) config('crm.sheet_id'),
            'project_id'         => $projectId ? (int) $projectId : null,
            'project_name'       => $projectId ? \App\Models\Project::find($projectId)?->name : null,
            'is_current_project' => $projectId && (int) $projectId === (int) $this->projectId($request),
            'last_check'         => $lastCheck = \App\Models\Setting::get('crm.sheet_last_check'),
            // Zamanlayıcı her 10 dk'da kontrol eder; 25 dk'dır kontrol yoksa çalışmıyor olabilir
            'scheduler_ok'       => $lastCheck ? \Carbon\Carbon::parse($lastCheck)->gt(now()->subMinutes(25)) : null,
            'last_sync'          => \App\Models\Setting::get('crm.sheet_last_sync'),
            'interval_minutes'   => 10,
        ]]);
    }

    /**
     * Otomatik senkronu beklemeden hemen çalıştırır (yanıt gönderildikten sonra).
     */
    public function runSheetSync(Request $request)
    {
        $projectId = \App\Models\Setting::get('crm.sheet_project_id') ?? config('crm.sheet_project_id');
        if (!config('crm.sheet_id') || !$projectId) {
            return response()->json(['message' => 'Otomatik senkron henüz açılmadı. Önce "Kayıtlı Google Sheet" ile bir aktarım yapın.'], 422);
        }
        app()->terminating(fn() => \Illuminate\Support\Facades\Artisan::call('leads:sync-sheet', ['--force' => true]));
        return response()->json(['message' => 'Senkron başlatıldı.'], 202);
    }

    /**
     * Lead'i başka projeye aktarır. Hedef projede aynı kişi varsa onunla birleştirir (mükerrer açılmaz).
     */
    public function transfer(Request $request, Lead $lead, LeadTransferService $service)
    {
        $data = $request->validate([
            'project_id' => 'required|integer|exists:projects,id',
            'note'       => 'nullable|string|max:1000',
        ]);

        $user = $request->user();
        $target = Project::findOrFail($data['project_id']);
        if (!$user->hasRole('Admin') && !$user->projects()->where('projects.id', $target->id)->exists()) {
            return response()->json(['message' => 'Hedef projeye erişim yetkiniz yok.'], 403);
        }

        $result = $service->transfer($lead, $target, $user, $data['note'] ?? null);
        $result['lead']->load(self::LIST_RELATIONS);

        return response()->json([
            'message' => $result['merged']
                ? "{$target->name} projesinde aynı kişi bulundu, kayıtlar birleştirildi."
                : "Lead {$target->name} projesine aktarıldı.",
            'merged'  => $result['merged'],
            'project' => ['id' => $target->id, 'name' => $target->name],
            'data'    => new LeadResource($result['lead']),
        ]);
    }

    /**
     * Birleşik zaman çizelgesi: aktiviteler + durum değişimleri + teklifler (yeniden eskiye).
     */
    public function timeline(Lead $lead)
    {
        $items = collect();

        foreach ($lead->activities()->with('user:id,name')->get() as $a) {
            $items->push([
                'kind'    => 'activity',
                'id'      => $a->id,
                'at'      => ($a->occurred_at ?? $a->created_at)?->toIso8601String(),
                'type'    => $a->type,
                'subject' => $a->subject,
                'notes'   => $a->notes,
                'outcome' => $a->outcome,
                'channel' => $a->channel,
                'source'  => $a->source,
                'due_date'     => $a->due_date?->toIso8601String(),
                'is_completed' => (bool) $a->is_completed,
                'user'    => $a->user ? ['id' => $a->user->id, 'name' => $a->user->name] : null,
            ]);
        }

        foreach ($lead->statusHistories()->with('user:id,name')->get() as $h) {
            $items->push([
                'kind' => 'status',
                'id'   => $h->id,
                'at'   => $h->created_at?->toIso8601String(),
                'from' => $h->from_status,
                'to'   => $h->to_status,
                'note' => $h->note,
                'user' => $h->user ? ['id' => $h->user->id, 'name' => $h->user->name] : null,
            ]);
        }

        foreach ($lead->offers()->get() as $o) {
            $items->push([
                'kind'        => 'offer',
                'id'          => $o->id,
                'at'          => $o->created_at?->toIso8601String(),
                'offer_no'    => $o->offer_no,
                'status'      => $o->status,
                'final_price' => (float) $o->final_price,
            ]);
        }

        return response()->json(['data' => $items->sortByDesc('at')->values()]);
    }

    /**
     * Filtreli liste CSV olarak (Excel uyumlu: UTF-8 BOM, ';' ayraç).
     */
    public function export(Request $request): StreamedResponse
    {
        $query = Lead::query()->with(['customer', 'assignee:id,name']);
        LeadQuery::apply($query, $request);
        LeadQuery::sort($query, $request->query('sort'));

        $labels = [
            'new' => 'Yeni', 'unreachable' => 'Ulaşılamadı', 'contacted' => 'Görüşüldü', 'follow_up' => 'Takipte',
            'qualified' => 'Nitelikli', 'appointment' => 'Randevu', 'proposal' => 'Teklif', 'won' => 'Satış',
            'lost' => 'Kayıp', 'invalid' => 'Geçersiz',
        ];

        $filename = 'leadler-' . now()->format('Y-m-d-His') . '.csv';

        return response()->streamDownload(function () use ($query, $labels) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['ID', 'Başvuru', 'Ad Soyad', 'Telefon', 'E-posta', 'Durum', 'Öncelik', 'Son Sonuç', 'Deneme',
                'Sonraki Takip', 'Atanan', 'Kaynak', 'Platform', 'Kampanya', 'Reklam', 'Amaç', 'Tercih', 'Kayıp Nedeni', 'Etiketler'], ';');
            $query->chunk(500, function ($leads) use ($out, $labels) {
                foreach ($leads as $l) {
                    fputcsv($out, [
                        $l->id,
                        $l->submitted_at?->timezone(config('app.timezone'))->format('d.m.Y H:i'),
                        $l->full_name ?: ($l->customer?->displayName() ?? $l->title),
                        $l->phone ?: $l->customer?->phone,
                        $l->email ?: $l->customer?->email,
                        $labels[$l->status] ?? $l->status,
                        $l->priority,
                        $l->last_outcome ? (Outcome::LABELS[$l->last_outcome] ?? $l->last_outcome) : '',
                        $l->contact_attempts,
                        $l->next_follow_up_at?->timezone(config('app.timezone'))->format('d.m.Y H:i'),
                        $l->assignee?->name,
                        $l->source,
                        $l->platform,
                        $l->campaign_name,
                        $l->ad_name,
                        $l->purpose,
                        $l->contact_preference,
                        $l->lost_reason,
                        implode(', ', $l->tags ?? []),
                    ], ';');
                }
            });
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function destroy(Lead $lead)
    {
        $lead->delete();
        return response()->noContent();
    }

    private function rules(bool $creating): array
    {
        return [
            'customer_id'        => 'nullable|exists:customers,id',
            'unit_id'            => 'nullable|exists:units,id',
            'title'              => ($creating ? 'required' : 'nullable') . '|string|max:255',
            'description'        => 'nullable|string',
            'source'             => 'nullable|string|max:255',
            'status'             => 'nullable|string|' . Lead::statusRule(),
            'expected_value'     => 'nullable|numeric',
            'assigned_to'        => 'nullable|exists:users,id',
            'active_project_id'  => ($creating ? 'required' : 'nullable') . '|exists:projects,id',
            'full_name'          => 'nullable|string|max:255',
            'phone'              => 'nullable|string|max:50',
            'email'              => 'nullable|email|max:255',
            'platform'           => 'nullable|string|max:10',
            'purpose'            => 'nullable|string|in:' . implode(',', Lead::PURPOSES),
            'contact_preference' => 'nullable|string|in:' . implode(',', Lead::CONTACT_PREFERENCES),
            'priority'           => 'nullable|string|in:' . implode(',', Lead::PRIORITIES),
            'next_follow_up_at'  => 'nullable|date',
            'lost_reason'        => 'nullable|string|max:255',
            'tags'               => 'nullable|array',
            'tags.*'             => 'string|max:50',
            'submitted_at'       => 'nullable|date',
        ];
    }
}
