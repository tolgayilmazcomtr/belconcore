<?php

/*
|--------------------------------------------------------------------------
| Google Sheet / Meta export → CORE eşleme tablosu (yol haritası 0.2, 3.2, 3.3)
|--------------------------------------------------------------------------
| Metinler TextNormalizer::forCompare ile sadeleştirildikten sonra aranır
| (küçük harf, noktalama yok). Anahtar kelimeler de aynı biçimde yazılmalı.
|
| Durum önceliği: invalid > lost > proposal > appointment > follow_up > contacted > unreachable > new
*/

return [

    // "Priority" kolonundaki bu değer durum değil öncelik bildirir
    'high_intent' => ['high intent'],

    // Kategori → [anahtar kelimeler]. Sıra önemli değil; öncelik 'status_precedence' ile belirlenir.
    'categories' => [
        'invalid' => [
            'servis dışı', 'numara servis', 'numara kapalı kullanılmıyor',
            'yanlış no', 'yanlış numara', 'yanlış nu', 'hatalı no', 'hatalı numara', 'eksik nu', 'eksik no',
            'numara hatalı', 'numara yanlış', 'kullanılmıyor',
        ],
        'lost' => [
            'uygun bulmadı', 'uygun bulunmadı', 'istememiş', 'kabul etmedi', 'bütçesi yok', 'bütçe dışında', 'malzeme satışı', 'karıştırmış', 'ev alamayacak',
            'bütçe yetersiz', 'bütçe yetrsiz', 'bütçe sınırlı', 'bütçe uymadı', 'bütçesini aşıyor', 'birikimi yok', 'bütçem yok', 'konumu beğenmedi', 'konum beğenmedi', 'teslimat tarihi uymadı', 'teslim tarihi uymadı', 'ev aramıyor', 'planı yok', 'askıya almış', 'arsa takası', 'kiralık', 'mahalle içi uygun değil', 'merkezden düşünüyor', 'hayırlı olsun', 'keyfi aramış', 'meraktan', 'merak etmiş', 'merak edip', 'kendileri de inşaat', 'almaktan vazgeç', 'iptal',
            'kayıp', 'yanlış talep', 'istemiyor', 'ilgilenmiyor', 'ilgilenmemiş', 'vazgeçti', 'vazgeçmiş',
            'başka yerden', 'başka proje', 'bütçe uygun değil', 'bütçe uymamış', 'bütçe uymuyor', 'bütçe yok',
            'bütçeyi toparlayamamış', 'maddiyat', 'konum uzak', 'konumu uygun bulmamış', 'merkez istiyor',
            'karar kılmış', 'fiyat yüksek', 'uymuyor',
        ],
        'proposal' => [
            'teklif iletildi', 'teklif verildi', 'teklif gönderildi', 'teklif yapıldı',
        ],
        'appointment' => [
            'rand', 'ofis görüşmesi', 'evlere bakacak',
            'ctesi', 'cumartesi', 'uğrayacak', 'uğrayacağ', 'görecek', 'görmek istiyor', 'ulaşım sağlanacak', 'ulaşım sağlayacak', 'davet edildi', 'geldiklerinde görüşecek',
            'randevu', 'rand alacak', 'ofise davet', 'ofise gel', 'ofise uğra', 'ofisi ziyaret', 'ofise geldi',
            'ziyaret', 'gelecekler', 'gelecek', 'gelecekmiş', 'görmeye', 'yerinde gör',
        ],
        'follow_up' => [
            'bütçe', 'arası', 'ara', 'ptesi', 'pazartesi', 'salı', 'çarşamba', 'perşembe', 'cuma', 'günü', 'yarın', 'değerlendiriyor', 'gelemiyor', 'gelemez', 'çıkamamış', 'bekletmek', 'beklemeye', 'planlama yapmamış', 'danışmak', 'iletecek', 'aramak istedi', 'haber edecek', 'uygun olamamış', 'konuşmak istemedi', 'sonra', 'uygunluk bulamamış', 'düşünebilir', 'gelebilir', 'gelme ihtimali',
            'uygun değil', 'uygunluğu yok', 'uygunlukları yok', 'uygun olamıyor', 'danışacak', 'soracak', 'eşiyle görüşecek', 'sonrası', 'gelmemiş', 'gelmedi', 'gelmeyecek', 'gelemeyecek', 'gelemeyebilir', 'il dışında', 'il dışına', 'haftaya', 'hafta içi', 'hftaiçi', 'haftaiçi', 'pazar', 'fiyat', 'aralık verildi', 'dip fiyat', 'bilgi akt', 'aktarılacak', 'aktarıldı', 'wp', 'whatsapp', 'yazılı kanal', 'peşinat', 'vade', 'kalanı', 'aylık', 'milyon', 'yeni proje', 'roje talep', 'bekletecek', 'alabilir', 'haber verecek', 'teklif', 'dönmemiş', 'dönmedi', 'nest', 'numara paylaşacak', 'm2 düşük', '4 1 istiyor', '3 1 istiyor', '2 1 istiyor', '2 1 talep', '3 1 talep',
            'takip', 'hatırlatma', 'hatırlat', 'arayacak', 'ararım', 'aranacak', 'dönüş', 'dönecek',
            'katalog', 'bilgi verildi', 'iletildi', 'iletilecek', 'düşünecek', 'değerlendirecek', 'konuşacak',
            'daha sonra', 'bekliyor', 'kendisi ulaşmak', 'ulaşacak', 'görüşemedi', 'görüşememiş', 'gelince',
        ],
        'contacted' => [
            'talep', 'istiyor', 'sordu', 'yaşıyor', 'dedi', 'söyledi', 'paylaşmadı', 'kapattı', 'konuşmadı', 'bakıyor', 'düşünüyor',
            'görüşüldü', 'görüşüldu', 'gorusuldu', 'konuşuldu', 'görüştük', 'bilgi alındı', 'bilgilendirildi',
        ],
        'unreachable' => [
            'cevp yok', 'cvvp yok', 'evde yoktu',
            'açmıyor', 'telefon kapalı', 'ulaşılam',
            'cvp yok', 'cevap yok', 'cevap vermedi', 'cevapsız', 'meşgul', 'ulaşılamadı', 'ulaşılamıyor',
            'ulaşılmadı', 'ulaşamadım', 'açmadı', 'kapalı', 'anons', 'erişilemiyor', 'telefonu kapalı',
        ],
    ],

    'status_precedence' => ['invalid', 'lost', 'proposal', 'appointment', 'follow_up', 'contacted', 'unreachable'],

    // Kategori → tek notun "temas sonucu" (activities.outcome)
    'category_outcome' => [
        'invalid'     => 'wrong_number',
        'lost'        => 'not_interested',
        'proposal'    => 'offer_sent',
        'appointment' => 'appointment_set',
        'follow_up'   => 'info_sent',
        'contacted'   => 'answered',
        'unreachable' => 'no_answer',
    ],

    // Daha ayrıntılı sonuç (kategori içi)
    'outcome_overrides' => [
        'meşgul'         => 'busy',
        'ulaşılamadı'    => 'unreachable',
        'ulaşılamıyor'   => 'unreachable',
        'ulaşılmadı'     => 'unreachable',
        'kapalı'         => 'unreachable',
        'hatırlatma'     => 'callback_requested',
        'arayacak'       => 'callback_requested',
        'ararım'         => 'callback_requested',
        'dönüş'          => 'callback_requested',
    ],

    // Kayıp nedeni çıkarımı (ilk eşleşen)
    'lost_reasons' => [
        'merak'          => 'Sadece merak / bilgi',
        'keyfi'          => 'Sadece merak / bilgi',
        'hayırlı olsun'  => 'Alıcı değil',
        'inşaat'         => 'Alıcı değil',
        'teslim'         => 'Teslim tarihi uymuyor',
        'kiralık'        => 'Kiralık arıyor',
        'birikim'        => 'Bütçe uygun değil',
        'arsa takası'    => 'Takas istiyor',
        'askıya'         => 'Alımı erteledi',
        'aramıyor'       => 'Alıcı değil',
        'bütçe'          => 'Bütçe uygun değil',
        'maddiyat'       => 'Bütçe uygun değil',
        'fiyat'          => 'Fiyat yüksek',
        'konum'          => 'Konum uygun değil',
        'merkez'         => 'Konum uygun değil',
        'yanlış talep'   => 'Yanlış talep',
        '4 1'            => 'Daire tipi uygun değil',
        'küçük'          => 'Daire tipi uygun değil',
        'm2'             => 'Daire tipi uygun değil',
        'başka'          => 'Başka projeyi tercih etti',
    ],

    // Form cevapları
    'purpose' => [
        'oturum'  => 'residence',
        'yatırım' => 'investment',
        'bilgi'   => 'info',
    ],
    'contact_preference' => [
        'fiyat'   => 'price_first',
        'telefon' => 'phone',
        'ofis'    => 'office_visit',
    ],

    // Meta'nın yetki hatası metinleri (kampanya/reklam seti adı yerine yazılmış olabilir)
    'meta_error_markers' => ['yeterli izniniz yok', 'enough permission'],
];
