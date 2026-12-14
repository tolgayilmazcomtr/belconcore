<?php

namespace App\Http\Controllers;

use App\Models\LeadSource;
use App\Models\Setting;
use Illuminate\Http\Request;

/**
 * CRM ayarları (proje bazlı): aranmayan lead uyarısı, Sheet senkron geçmişi, atama kuralı.
 */
class CrmSettingsController extends Controller
{
    public function show(Request $request)
    {
        $pid = (int) $this->projectId($request);
        $source = LeadSource::where('project_id', $pid)->where('type', 'sheet')->orderBy('id')->first();
        return response()->json(['data' => [
            'sla_enabled'      => (bool) Setting::get('crm.sla_enabled', true, $pid),
            'sla_minutes'      => (int) Setting::get('crm.first_contact_sla_minutes', 30, $pid),
            'assignment'       => [
                'strategy'            => $source?->assignment_strategy ?? 'auto',
                'default_assignee_id' => $source?->default_assignee_id,
                'assignee_pool'       => $source?->assignee_pool ?? [],
            ],
            'sync_history'     => Setting::get('crm.sheet_sync_history', []) ?: [],
        ]]);
    }

    public function update(Request $request)
    {
        abort_unless($request->user()->hasAnyRole(['Admin', 'Project Manager']), 403, 'Bu ayarları yalnızca yöneticiler değiştirebilir.');
        $data = $request->validate([
            'sla_enabled'                    => 'nullable|boolean',
            'sla_minutes'                    => 'nullable|integer|min:5|max:1440',
            'assignment'                     => 'nullable|array',
            'assignment.strategy'            => 'required_with:assignment|in:auto,none,fixed,round_robin',
            'assignment.default_assignee_id' => 'nullable|exists:users,id',
            'assignment.assignee_pool'       => 'nullable|array',
            'assignment.assignee_pool.*'     => 'integer|exists:users,id',
        ]);
        $pid = (int) $this->projectId($request);

        if (array_key_exists('sla_enabled', $data)) Setting::put('crm.sla_enabled', (bool) $data['sla_enabled'], $pid);
        if (!empty($data['sla_minutes'])) Setting::put('crm.first_contact_sla_minutes', (int) $data['sla_minutes'], $pid);

        if (!empty($data['assignment'])) {
            $a = $data['assignment'];
            $q = LeadSource::where('project_id', $pid)->where('type', 'sheet');
            if ($a['strategy'] === 'auto') {
                // "Otomatik": kural yok → projede tek satışçı varsa ona atanır
                $q->delete();
            } else {
                $src = $q->orderBy('id')->first() ?? new LeadSource(['project_id' => $pid, 'type' => 'sheet', 'name' => 'Google Sheet (Meta)']);
                $src->fill([
                    'assignment_strategy' => $a['strategy'],
                    'default_assignee_id' => $a['default_assignee_id'] ?? null,
                    'assignee_pool'       => $a['assignee_pool'] ?? [],
                    'is_active'           => true,
                ])->save();
            }
        }

        return $this->show($request);
    }
}
