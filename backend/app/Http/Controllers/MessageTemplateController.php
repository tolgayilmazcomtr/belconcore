<?php

namespace App\Http\Controllers;

use App\Models\MessageTemplate;
use App\Models\Setting;
use Illuminate\Http\Request;

/**
 * Hazır mesajlar (WhatsApp). Değişkenler: {ad} {ad_soyad} {proje} {satisci} {firma}
 */
class MessageTemplateController extends Controller
{
    public function index(Request $request)
    {
        $projectId = (int) $this->projectId($request);
        // İlk kullanımda örnek mesajlar bir kez eklenir (kullanıcı hepsini silse de tekrar eklenmez)
        $seedKey = 'crm.message_templates_seeded';
        if (!Setting::get($seedKey, false, $projectId) && !MessageTemplate::where('project_id', $projectId)->exists()) {
            MessageTemplate::seedDefaults($projectId, $request->user()->id);
            Setting::put($seedKey, true, $projectId);
        }

        return response()->json(['data' => MessageTemplate::where('project_id', $projectId)
            ->where('channel', $request->query('channel', 'whatsapp'))
            ->orderBy('sort_order')->orderBy('id')->get()]);
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->rules(true));
        $projectId = (int) $this->projectId($request);
        $data['project_id'] = $projectId;
        $data['created_by'] = $request->user()->id;
        $data['sort_order'] ??= (int) MessageTemplate::where('project_id', $projectId)->max('sort_order') + 1;
        return response()->json(['data' => MessageTemplate::create($data)], 201);
    }

    public function update(Request $request, int $id)
    {
        $t = MessageTemplate::findOrFail($id);
        $t->update($request->validate($this->rules(false)));
        return response()->json(['data' => $t]);
    }

    public function destroy(int $id)
    {
        MessageTemplate::findOrFail($id)->delete();
        return response()->noContent();
    }

    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';
        return [
            'title'      => "{$req}|string|max:100",
            'body'       => "{$req}|string|max:2000",
            'channel'    => 'nullable|string|in:whatsapp',
            'sort_order' => 'nullable|integer|min:0',
            'is_active'  => 'nullable|boolean',
        ];
    }
}
