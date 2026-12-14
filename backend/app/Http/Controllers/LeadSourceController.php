<?php

namespace App\Http\Controllers;

use App\Models\LeadSource;
use Illuminate\Http\Request;

/**
 * Lead kaynağı ve otomatik atama kuralları (Sheet, API, Meta formu).
 */
class LeadSourceController extends Controller
{
    public function index(Request $request)
    {
        return response()->json(['data' => LeadSource::with('defaultAssignee:id,name')->orderBy('id')->get()]);
    }

    public function store(Request $request)
    {
        $this->authorizeManage($request);
        $data = $request->validate($this->rules(true));
        $data['project_id'] = $this->projectId($request);
        return response()->json(['data' => LeadSource::create($data)], 201);
    }

    public function update(Request $request, int $id)
    {
        $this->authorizeManage($request);
        $source = LeadSource::findOrFail($id);
        $source->update($request->validate($this->rules(false)));
        return response()->json(['data' => $source]);
    }

    public function destroy(Request $request, int $id)
    {
        $this->authorizeManage($request);
        LeadSource::findOrFail($id)->delete();
        return response()->noContent();
    }

    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';
        return [
            'type'                => "{$req}|string|in:sheet,meta_form,api",
            'external_id'         => 'nullable|string|max:255',
            'name'                => "{$req}|string|max:255",
            'default_assignee_id' => 'nullable|exists:users,id',
            'assignment_strategy' => 'nullable|string|in:round_robin,fixed,none',
            'assignee_pool'       => 'nullable|array',
            'assignee_pool.*'     => 'integer|exists:users,id',
            'field_mapping'       => 'nullable|array',
            'is_active'           => 'nullable|boolean',
        ];
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless($request->user()?->hasAnyRole(['Admin', 'Project Manager']), 403, 'Bu işlem için yetkiniz yok.');
    }
}
