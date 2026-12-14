<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\Lead;
use App\Models\LeadStatusHistory;
use App\Models\User;
use App\Services\Crm\Outcome;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * CRM Özeti: seçilen tarih aralığında gelen lead'ler, görüşmeler, dönüşüm ve kırılımlar.
 * Her metrik bir önceki eşit uzunluktaki dönemle karşılaştırılır. Günler Türkiye saatine göre sayılır.
 * Veri hacmi birkaç bin lead olduğundan hesaplama veritabanından bağımsız olarak PHP'de yapılır.
 */
class CrmDashboardController extends Controller
{
    private const TZ = 'Europe/Istanbul';

    /** Görüşme sayılan temaslar */
    private const CONTACT_TYPES = ['call', 'whatsapp', 'visit', 'meeting'];

    /** Kişiye ulaşılmış (konuşulmuş) sonuçlar */
    private const REACHED = ['answered', 'not_interested', 'callback_requested', 'info_sent', 'appointment_set', 'visited', 'offer_sent'];

    public function index(Request $request)
    {
        $request->validate([
            'from' => 'nullable|date',
            'to'   => 'nullable|date|after_or_equal:from',
        ]);

        $projectId = $this->projectId($request);
        $leads = Lead::query()->where('project_id', $projectId)->get([
            'id', 'title', 'full_name', 'status', 'priority', 'platform', 'campaign_name', 'adset_name', 'ad_name',
            'purpose', 'contact_preference', 'assigned_to', 'lost_reason', 'contact_attempts', 'next_follow_up_at',
            'first_contact_at', 'submitted_at', 'created_at', 'external_source',
        ]);
        $leads->each(fn($l) => $l->setAttribute('_at', $l->submitted_at ?? $l->created_at));

        // ── Tarih aralığı (Türkiye saati, uçlar dahil) ──
        $to = $request->filled('to') ? Carbon::parse($request->query('to'), self::TZ)->endOfDay() : now(self::TZ)->endOfDay();
        if ($request->filled('from')) {
            $from = Carbon::parse($request->query('from'), self::TZ)->startOfDay();
        } elseif ($request->query('range') === 'all') {
            $first = $leads->min('_at');
            $from = ($first ? Carbon::parse($first)->timezone(self::TZ) : now(self::TZ))->startOfDay();
        } else {
            $from = $to->copy()->subDays(29)->startOfDay();
        }
        $days = (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1;
        $prevTo = $from->copy()->subSecond();
        $prevFrom = $from->copy()->subDays($days)->startOfDay();

        $activities = Activity::query()->where('project_id', $projectId)
            ->where(fn($q) => $q->whereBetween('occurred_at', [$prevFrom->copy()->utc(), $to->copy()->utc()])
                ->orWhere(fn($w) => $w->whereNull('occurred_at')->whereBetween('created_at', [$prevFrom->copy()->utc(), $to->copy()->utc()])))
            ->get(['id', 'lead_id', 'type', 'outcome', 'occurred_at', 'created_at', 'user_id', 'source', 'subject', 'notes'])
            ->each(fn($a) => $a->setAttribute('_at', $a->occurred_at ?? $a->created_at))
            ->filter(fn($a) => $this->isContact($a))
            ->values();

        $histories = LeadStatusHistory::query()
            ->whereIn('lead_id', $leads->pluck('id'))
            ->whereNotNull('from_status') // oluşturma kaydı değil, gerçek geçiş
            ->whereBetween('created_at', [$prevFrom->copy()->utc(), $to->copy()->utc()])
            ->get(['lead_id', 'from_status', 'to_status', 'created_at', 'user_id']);

        $cur = $this->kpis($leads, $activities, $histories, $from, $to);
        $prev = $this->kpis($leads, $activities, $histories, $prevFrom, $prevTo);

        $leadsIn = $leads->filter(fn($l) => $this->in($l->_at, $from, $to))->values();
        $actsIn = $activities->filter(fn($a) => $this->in($a->_at, $from, $to))->values();

        return response()->json(['data' => [
            'range'      => [
                'from' => $from->toDateString(), 'to' => $to->toDateString(), 'days' => $days,
                'prev_from' => $prevFrom->toDateString(), 'prev_to' => $prevTo->toDateString(),
            ],
            'kpis'       => $cur,
            'previous'   => $prev,
            'snapshot'   => $this->snapshot($leads, $request),
            'series'     => $this->series($leadsIn, $actsIn, $from, $to, $days),
            'funnel'     => $this->funnel($leadsIn),
            'breakdowns' => [
                'platform' => $this->breakdown($leadsIn, fn($l) => match ($l->platform) { 'ig' => 'Instagram', 'fb' => 'Facebook', null, '' => 'Diğer / manuel', default => $l->platform }),
                'campaign' => $this->breakdown($leadsIn, fn($l) => $l->campaign_name ?: '—'),
                'ad'       => $this->breakdown($leadsIn, fn($l) => $l->ad_name ?: '—', 10),
                'purpose'  => $this->breakdown($leadsIn, fn($l) => match ($l->purpose) { 'residence' => 'Oturum', 'investment' => 'Yatırım', 'info' => 'Sadece bilgi', default => 'Belirtilmemiş' }),
            ],
            'outcomes'     => $this->outcomes($actsIn),
            'lost_reasons' => $this->lostReasons($leads, $histories, $from, $to),
            'team'         => $this->team($actsIn, $histories->filter(fn($h) => $this->in($h->created_at, $from, $to))),
            'heatmap'      => $this->heatmap($leadsIn),
            'recent'       => $this->recent($projectId, $leads),
        ]]);
    }

    private function isContact($a): bool
    {
        if (($a->source ?? null) === 'system' || $a->type === 'system' || $a->type === 'status_change') return false;
        return in_array($a->type, self::CONTACT_TYPES, true) || $a->outcome !== null;
    }

    private function in($at, CarbonInterface $from, CarbonInterface $to): bool
    {
        if (!$at) return false;
        $t = $at instanceof CarbonInterface ? $at : Carbon::parse($at);
        return $t->gte($from) && $t->lte($to);
    }

    private function kpis(Collection $leads, Collection $acts, Collection $hist, CarbonInterface $from, CarbonInterface $to): array
    {
        $leadsIn = $leads->filter(fn($l) => $this->in($l->_at, $from, $to));
        $actsIn = $acts->filter(fn($a) => $this->in($a->_at, $from, $to));
        $histIn = $hist->filter(fn($h) => $this->in($h->created_at, $from, $to));
        $entered = fn(array $st) => $histIn->whereIn('to_status', $st)->pluck('lead_id')->unique()->count();

        // İlk dönüş süresi: yalnızca CRM'de gerçek zamanlı kaydedilenler (aktarımda first_contact = başvuru anı)
        $resp = $leadsIn->filter(fn($l) => $l->first_contact_at && $l->_at && $l->first_contact_at->gt(Carbon::parse($l->_at)->addSeconds(5)))
            ->map(fn($l) => Carbon::parse($l->_at)->diffInMinutes($l->first_contact_at))
            ->sort()->values();

        $total = $leadsIn->count();
        $worked = $leadsIn->filter(fn($l) => $l->status !== 'new')->count();

        return [
            'leads_in'             => $total,
            'high_intent_in'       => $leadsIn->where('priority', 'high')->count(),
            'contacted_leads'      => $actsIn->pluck('lead_id')->unique()->count(),
            'reached_leads'        => $actsIn->filter(fn($a) => in_array($a->outcome, self::REACHED, true))->pluck('lead_id')->unique()->count(),
            'contact_actions'      => $actsIn->count(),
            'appointments'         => $entered(['appointment']),
            'proposals'            => $entered(['proposal']),
            'won'                  => $entered(['won']),
            'lost'                 => $entered(['lost', 'invalid']),
            'worked_rate'          => $total ? round($worked / $total, 4) : null, // dönemde gelen lead'lerden işlem görenler
            'median_response_min'  => $resp->isEmpty() ? null : (int) $resp[intdiv($resp->count(), 2)],
            'response_sample'      => $resp->count(),
        ];
    }

    private function snapshot(Collection $leads, Request $request): array
    {
        $now = now();
        $open = $leads->filter(fn($l) => !in_array($l->status, Lead::CLOSED_STATUSES, true));
        $todayStart = now(self::TZ)->startOfDay()->utc();
        $todayEnd = now(self::TZ)->endOfDay()->utc();
        return [
            'total'                   => $leads->count(),
            'open'                    => $open->count(),
            'uncontacted'             => $leads->where('status', 'new')->where('contact_attempts', 0)->count(),
            'high_intent_uncontacted' => $leads->where('status', 'new')->where('contact_attempts', 0)->where('priority', 'high')->count(),
            'follow_up_overdue'       => $open->filter(fn($l) => $l->next_follow_up_at && $l->next_follow_up_at->lt($now))->count(),
            'follow_up_today'         => $open->filter(fn($l) => $l->next_follow_up_at && $l->next_follow_up_at->between($todayStart, $todayEnd))->count(),
            'unassigned_open'         => $open->whereNull('assigned_to')->count(),
            'by_status'               => collect(Lead::STATUSES)->mapWithKeys(fn($s) => [$s => $leads->where('status', $s)->count()]),
        ];
    }

    /** Günlük seri; 92 günden uzun aralıklarda haftalık */
    private function series(Collection $leadsIn, Collection $actsIn, CarbonInterface $from, CarbonInterface $to, int $days): array
    {
        $weekly = $days > 92;
        $key = fn($at) => $weekly
            ? Carbon::parse($at)->timezone(self::TZ)->startOfWeek()->toDateString()
            : Carbon::parse($at)->timezone(self::TZ)->toDateString();

        $buckets = [];
        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            $k = $weekly ? $d->copy()->startOfWeek()->toDateString() : $d->toDateString();
            $buckets[$k] ??= ['date' => $k, 'leads' => 0, 'contacted' => 0, 'reached' => 0];
        }
        foreach ($leadsIn as $l) { $k = $key($l->_at); if (isset($buckets[$k])) $buckets[$k]['leads']++; }
        foreach ($actsIn->groupBy(fn($a) => $key($a->_at)) as $k => $group) {
            if (!isset($buckets[$k])) continue;
            $buckets[$k]['contacted'] = $group->pluck('lead_id')->unique()->count();
            $buckets[$k]['reached'] = $group->filter(fn($a) => in_array($a->outcome, self::REACHED, true))->pluck('lead_id')->unique()->count();
        }
        return ['granularity' => $weekly ? 'week' : 'day', 'points' => array_values($buckets)];
    }

    /** Dönemde gelen lead'lerin bugünkü durumları (pipeline sırasıyla) */
    private function funnel(Collection $leadsIn): array
    {
        return collect(Lead::STATUSES)->map(fn($s) => ['status' => $s, 'count' => $leadsIn->where('status', $s)->count()])
            ->filter(fn($r) => $r['count'] > 0 || !in_array($r['status'], ['qualified'], true))->values()->all();
    }

    private function breakdown(Collection $leadsIn, callable $keyFn, int $limit = 8): array
    {
        $rows = $leadsIn->groupBy($keyFn)->map(function ($g, $k) {
            $n = $g->count();
            $worked = $g->filter(fn($l) => $l->status !== 'new')->count();
            $hot = $g->whereIn('status', ['appointment', 'proposal', 'won'])->count();
            return [
                'key' => (string) $k, 'leads' => $n, 'worked' => $worked, 'appointment_plus' => $hot,
                'won' => $g->where('status', 'won')->count(), 'lost' => $g->whereIn('status', ['lost', 'invalid'])->count(),
                'high_intent' => $g->where('priority', 'high')->count(),
                'appointment_rate' => $n ? round($hot / $n, 4) : 0,
            ];
        })->sortByDesc('leads')->values();

        if ($rows->count() > $limit) {
            $rest = $rows->slice($limit);
            $other = ['key' => 'Diğer (' . $rest->count() . ')'];
            foreach (['leads', 'worked', 'appointment_plus', 'won', 'lost', 'high_intent'] as $f) $other[$f] = $rest->sum($f);
            $other['appointment_rate'] = $other['leads'] ? round($other['appointment_plus'] / $other['leads'], 4) : 0;
            $rows = $rows->take($limit)->push($other);
        }
        return $rows->all();
    }

    private function outcomes(Collection $actsIn): array
    {
        return $actsIn->filter(fn($a) => $a->outcome)->groupBy('outcome')
            ->map(fn($g, $k) => ['outcome' => $k, 'label' => Outcome::LABELS[$k] ?? $k, 'count' => $g->count()])
            ->sortByDesc('count')->values()->all();
    }

    private function lostReasons(Collection $leads, Collection $hist, CarbonInterface $from, CarbonInterface $to): array
    {
        $ids = $hist->filter(fn($h) => in_array($h->to_status, ['lost', 'invalid'], true) && $this->in($h->created_at, $from, $to))->pluck('lead_id');
        // Aktarımla kayıp gelenler (geçiş kaydı yok): dönemde gelmiş kayıp lead'ler
        $imported = $leads->filter(fn($l) => in_array($l->status, ['lost', 'invalid'], true) && $this->in($l->_at, $from, $to))->pluck('id');
        $set = $ids->merge($imported)->unique();
        return $leads->whereIn('id', $set)->whereIn('status', ['lost', 'invalid'])
            ->groupBy(fn($l) => $l->lost_reason ?: 'Belirtilmemiş')
            ->map(fn($g, $k) => ['reason' => (string) $k, 'count' => $g->count()])
            ->sortByDesc('count')->take(8)->values()->all();
    }

    private function team(Collection $actsIn, Collection $histIn): array
    {
        $users = User::whereIn('id', $actsIn->pluck('user_id')->filter()->unique())->pluck('name', 'id');
        return $actsIn->groupBy(fn($a) => $a->user_id ?: 0)->map(function ($g, $uid) use ($users, $histIn) {
            return [
                'user_id'      => (int) $uid,
                'name'         => $uid ? ($users[$uid] ?? "#{$uid}") : 'Aktarım (Sheet / Başak)',
                'actions'      => $g->count(),
                'leads'        => $g->pluck('lead_id')->unique()->count(),
                'reached'      => $g->filter(fn($a) => in_array($a->outcome, self::REACHED, true))->pluck('lead_id')->unique()->count(),
                'appointments' => $uid ? $histIn->where('user_id', $uid)->where('to_status', 'appointment')->pluck('lead_id')->unique()->count() : 0,
            ];
        })->sortByDesc('actions')->values()->all();
    }

    /** Lead geliş saatleri: haftanın günü (0=Pzt) × saat */
    private function heatmap(Collection $leadsIn): array
    {
        $grid = array_fill(0, 7, array_fill(0, 24, 0));
        foreach ($leadsIn as $l) {
            $t = Carbon::parse($l->_at)->timezone(self::TZ);
            $grid[$t->dayOfWeekIso - 1][$t->hour]++;
        }
        return $grid;
    }

    private function recent(int $projectId, Collection $leads): array
    {
        $names = $leads->mapWithKeys(fn($l) => [$l->id => $l->full_name ?: $l->title]);
        return Activity::query()->where('project_id', $projectId)
            ->where(fn($q) => $q->whereIn('type', self::CONTACT_TYPES)->orWhere(fn($w) => $w->where('type', 'note')->whereNull('source')))
            ->with('user:id,name')
            ->orderByDesc('created_at')->limit(12)
            ->get(['id', 'lead_id', 'type', 'outcome', 'subject', 'notes', 'user_id', 'occurred_at', 'created_at'])
            ->map(fn($a) => [
                'id' => $a->id, 'lead_id' => $a->lead_id, 'lead' => $names[$a->lead_id] ?? "#{$a->lead_id}",
                'type' => $a->type, 'outcome' => $a->outcome, 'outcome_label' => $a->outcome ? (Outcome::LABELS[$a->outcome] ?? $a->outcome) : null,
                'notes' => $a->notes ? mb_substr($a->notes, 0, 140) : null, 'user' => $a->user?->name,
                'at' => ($a->occurred_at ?? $a->created_at)?->toIso8601String(),
            ])->all();
    }
}
