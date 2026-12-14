<?php

namespace App\Services\Crm;

use App\Models\Lead;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Liste, Kanban, istatistik ve dışa aktarımda ortak kullanılan lead filtreleri (yol haritası 3.5).
 */
class LeadQuery
{
    public const SORTABLE = [
        'submitted_at', 'created_at', 'updated_at', 'next_follow_up_at', 'last_contact_at',
        'contact_attempts', 'title', 'expected_value', 'status', 'priority',
    ];

    public static function apply(Builder $q, Request $r, bool $withStatus = true): Builder
    {
        $statuses = self::list($r->query('status'));
        if ($withStatus && $statuses) $q->whereIn('leads.status', $statuses);

        if ($r->filled('assigned_to')) {
            $v = $r->query('assigned_to');
            if ($v === 'none') $q->whereNull('assigned_to');
            elseif ($v === 'me') $q->where('assigned_to', $r->user()?->id);
            else $q->whereIn('assigned_to', self::list($v));
        }
        if ($p = self::list($r->query('priority'))) $q->whereIn('priority', $p);
        if ($s = self::list($r->query('external_source'))) $q->whereIn('external_source', $s);
        if ($r->filled('source')) $q->where('source', $r->query('source'));
        if ($r->filled('campaign_id')) $q->where('campaign_id', $r->query('campaign_id'));
        if ($r->filled('adset_id')) $q->where('adset_id', $r->query('adset_id'));
        if ($r->filled('ad_id')) $q->where('ad_id', $r->query('ad_id'));
        if ($r->filled('platform')) $q->where('platform', $r->query('platform'));
        if ($p = self::list($r->query('purpose'))) $q->whereIn('purpose', $p);
        if ($r->filled('customer_id')) $q->where('customer_id', $r->query('customer_id'));
        if ($r->filled('last_outcome')) $q->whereIn('last_outcome', self::list($r->query('last_outcome')));

        if ($r->filled('submitted_from')) $q->where('submitted_at', '>=', $r->date('submitted_from')->startOfDay());
        if ($r->filled('submitted_to')) $q->where('submitted_at', '<=', $r->date('submitted_to')->endOfDay());

        if ($r->filled('attempts_min')) $q->where('contact_attempts', '>=', (int) $r->query('attempts_min'));
        if ($r->boolean('uncontacted')) $q->where('contact_attempts', 0)->where('leads.status', 'new');
        if ($r->boolean('open_only')) $q->whereNotIn('leads.status', Lead::CLOSED_STATUSES);

        if ($r->filled('has_notes')) {
            $method = $r->boolean('has_notes') ? 'whereExists' : 'whereNotExists';
            $q->{$method}(fn($s) => $s->selectRaw('1')->from('activities')
                ->whereColumn('activities.lead_id', 'leads.id')
                ->whereIn('activities.type', ['note', 'call', 'whatsapp', 'meeting', 'visit']));
        }

        if ($r->filled('follow_up')) {
            $now = now();
            match ($r->query('follow_up')) {
                'overdue' => $q->where('next_follow_up_at', '<', $now)->whereNotIn('leads.status', Lead::CLOSED_STATUSES),
                'today'   => $q->whereBetween('next_follow_up_at', [$now->copy()->startOfDay(), $now->copy()->endOfDay()]),
                'due'     => $q->where('next_follow_up_at', '<=', $now->copy()->endOfDay())->whereNotIn('leads.status', Lead::CLOSED_STATUSES),
                'week'    => $q->whereBetween('next_follow_up_at', [$now->copy()->startOfDay(), $now->copy()->addDays(7)->endOfDay()]),
                'none'    => $q->whereNull('next_follow_up_at')->whereNotIn('leads.status', Lead::CLOSED_STATUSES),
                default   => null,
            };
        }

        if ($tags = self::list($r->query('tags'))) {
            foreach ($tags as $tag) {
                $q->whereJsonContains('tags', $tag);
            }
        }

        if ($r->filled('search')) self::search($q, (string) $r->query('search'));

        return $q;
    }

    public static function search(Builder $q, string $term): void
    {
        $term = trim($term);
        if ($term === '') return;
        $like = '%' . mb_strtolower(str_replace(['%', '_'], ['\%', '\_'], $term), 'UTF-8') . '%';
        $phone = PhoneNormalizer::searchFragment($term);

        $q->where(function ($w) use ($like, $phone) {
            if ($phone) $w->orWhere('leads.phone_normalized', 'like', '%' . $phone . '%');
            $w->orWhereRaw('LOWER(leads.title) LIKE ?', [$like])
              ->orWhereRaw('LOWER(leads.full_name) LIKE ?', [$like])
              ->orWhereRaw('LOWER(leads.email) LIKE ?', [$like])
              ->orWhereExists(fn($s) => $s->selectRaw('1')->from('customers')
                  ->whereColumn('customers.id', 'leads.customer_id')
                  ->where(function ($c) use ($like, $phone) {
                      $c->whereRaw("LOWER(COALESCE(customers.first_name,'') || ' ' || COALESCE(customers.last_name,'')) LIKE ?", [$like])
                        ->orWhereRaw('LOWER(customers.company_name) LIKE ?', [$like]);
                      if ($phone) $c->orWhere('customers.phone_normalized', 'like', '%' . $phone . '%');
                  }))
              ->orWhereExists(fn($s) => $s->selectRaw('1')->from('activities')
                  ->whereColumn('activities.lead_id', 'leads.id')
                  ->whereRaw('LOWER(activities.notes) LIKE ?', [$like]));
        });
    }

    public static function sort(Builder $q, ?string $sort): Builder
    {
        $sort = $sort ?: '-submitted_at';
        $dir = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $col = ltrim($sort, '-');
        if (!in_array($col, self::SORTABLE, true)) $col = 'submitted_at';

        if ($col === 'priority') {
            $q->orderByRaw("CASE priority WHEN 'high' THEN 0 WHEN 'normal' THEN 1 ELSE 2 END " . ($dir === 'asc' ? 'desc' : 'asc'));
        } elseif (in_array($col, ['next_follow_up_at', 'last_contact_at', 'submitted_at'], true)) {
            // Boş tarihler her zaman sonda
            $q->orderByRaw("CASE WHEN leads.{$col} IS NULL THEN 1 ELSE 0 END")->orderBy("leads.{$col}", $dir);
        } else {
            $q->orderBy("leads.{$col}", $dir);
        }
        return $q->orderByDesc('leads.id');
    }

    /** "a,b" veya ["a","b"] → ["a","b"] */
    public static function list(mixed $v): array
    {
        if ($v === null || $v === '') return [];
        $arr = is_array($v) ? $v : explode(',', (string) $v);
        return array_values(array_filter(array_map('trim', $arr), fn($x) => $x !== ''));
    }
}
