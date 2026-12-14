<?php

namespace App\Http\Controllers;

use App\Jobs\IngestLeadJob;
use App\Models\Integration;
use App\Models\Lead;
use Illuminate\Http\Request;

class IntegrationController extends Controller
{
    // ── API anahtarı yönetimi (yalnızca Admin) ───────────────────────────────

    public function index(Request $request)
    {
        $this->authorizeAdmin($request);
        $items = Integration::where('project_id', $this->projectId($request))->orderByDesc('id')->get();
        return response()->json(['data' => $items]);
    }

    public function store(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'name'     => 'required|string|max:255',
            'scopes'   => 'nullable|array',
            'scopes.*' => 'string|in:leads:write',
        ]);

        [$integration, $plain] = Integration::issue(
            $this->projectId($request), $data['name'], $data['scopes'] ?? ['leads:write'], $request->user()->id
        );

        return response()->json([
            'data'    => $integration,
            'api_key' => $plain,
            'message' => 'Anahtar yalnızca bir kez gösterilir, güvenli bir yere kaydedin.',
        ], 201);
    }

    public function destroy(Request $request, int $id)
    {
        $this->authorizeAdmin($request);
        $integration = Integration::where('project_id', $this->projectId($request))->findOrFail($id);
        $integration->update(['is_active' => false]);
        return response()->json(['message' => 'Anahtar iptal edildi.']);
    }

    // ── Dış sistemden lead girişi (X-Api-Key) ────────────────────────────────

    /**
     * POST /api/integrations/leads — n8n / Zapier / Make için.
     * Lead kuyrukta işlenir; mükerrer kontrolü LeadIngestService'te yapılır.
     */
    public function ingestLead(Request $request)
    {
        $data = $request->validate([
            'external_source'    => 'nullable|string|in:meta,api,sheet',
            'external_id'        => 'nullable|string|max:255',
            'full_name'          => 'nullable|string|max:255',
            'phone'              => 'required_without:email|nullable|string|max:50',
            'email'              => 'required_without:phone|nullable|string|max:255',
            'title'              => 'nullable|string|max:255',
            'source'             => 'nullable|string|max:255',
            'platform'           => 'nullable|string|max:10',
            'campaign_id'        => 'nullable|string|max:255',
            'campaign_name'      => 'nullable|string|max:255',
            'adset_id'           => 'nullable|string|max:255',
            'adset_name'         => 'nullable|string|max:255',
            'ad_id'              => 'nullable|string|max:255',
            'ad_name'            => 'nullable|string|max:255',
            'form_id'            => 'nullable|string|max:255',
            'form_name'          => 'nullable|string|max:255',
            'purpose'            => 'nullable|string|in:' . implode(',', Lead::PURPOSES),
            'contact_preference' => 'nullable|string|in:' . implode(',', Lead::CONTACT_PREFERENCES),
            'form_answers'       => 'nullable|array',
            'priority'           => 'nullable|string|in:' . implode(',', Lead::PRIORITIES),
            'submitted_at'       => 'nullable|date',
            'note'               => 'nullable|string|max:5000',
        ]);

        $integration = $request->attributes->get('integration');
        IngestLeadJob::dispatch($integration->project_id, $data);

        return response()->json(['message' => 'Lead alındı, işleniyor.'], 202);
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->hasRole('Admin'), 403, 'Bu işlem yalnızca yöneticiler içindir.');
    }
}
