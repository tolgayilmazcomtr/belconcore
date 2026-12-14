<?php

namespace App\Models;

use App\Models\Scopes\ProjectScope;
use Illuminate\Database\Eloquent\Model;

class MessageTemplate extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['is_active' => 'boolean', 'sort_order' => 'integer'];

    /** Proje için ilk açılışta eklenen örnek WhatsApp mesajları */
    public const DEFAULTS = [
        ['İlk temas', "Merhaba {ad}, {proje} projemizle ilgili bilgi talebiniz bize ulaştı. Ben {satisci}, size yardımcı olmaktan memnuniyet duyarım. Uygun olduğunuz bir zamanda sizi arayabilir miyim?"],
        ['Ulaşamadık', "Merhaba {ad}, {proje} için sizi aradık ancak ulaşamadık. Size uygun bir saat paylaşırsanız tekrar arayalım. İyi günler dileriz."],
        ['Fiyat ve ödeme bilgisi', "Merhaba {ad}, {proje} projemizde farklı daire tipleri ve esnek ödeme seçeneklerimiz bulunuyor. İlgilendiğiniz daire tipini (2+1, 3+1 vb.) paylaşırsanız güncel fiyat ve ödeme planını hemen iletebilirim."],
        ['Katalog gönderimi', "Merhaba {ad}, {proje} kataloğumuzu ve konum bilgisini sizinle paylaşıyorum. Sorularınız için bana bu numaradan ulaşabilirsiniz. {satisci}"],
        ['Ofise davet', "Merhaba {ad}, {proje} satış ofisimizde sizi ağırlamaktan memnuniyet duyarız. Daireleri yerinde görmek için size uygun gün ve saati paylaşır mısınız?"],
        ['Randevu hatırlatma', "Merhaba {ad}, bugünkü {proje} görüşmemizi hatırlatmak isterim. Sizi bekliyoruz. Herhangi bir değişiklik olursa lütfen haber verin."],
    ];

    protected static function booted()
    {
        static::addGlobalScope(new ProjectScope);
    }

    public static function seedDefaults(int $projectId, ?int $userId = null): void
    {
        foreach (self::DEFAULTS as $i => [$title, $body]) {
            static::withoutGlobalScopes()->create([
                'project_id' => $projectId, 'channel' => 'whatsapp', 'title' => $title, 'body' => $body,
                'sort_order' => $i, 'created_by' => $userId,
            ]);
        }
    }
}
