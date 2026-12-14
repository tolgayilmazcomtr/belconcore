<?php

namespace App\Services\Crm;

use App\Models\Customer;

/**
 * Proje içinde müşteri eşleştirir: önce normalize telefon, sonra e-posta.
 * Eşleşme yoksa (istenirse) yeni müşteri oluşturur. Mevcut müşteride yalnızca boş alanları doldurur.
 */
class CustomerMatcher
{
    public function find(int $projectId, ?string $phone, ?string $email): ?Customer
    {
        $q = Customer::withoutGlobalScopes()->where('project_id', $projectId);

        $n = PhoneNormalizer::normalize($phone);
        if ($n) {
            $c = (clone $q)->where('phone_normalized', $n)->orderBy('id')->first();
            if ($c) return $c;
        }

        $e = $email ? mb_strtolower(trim($email)) : null;
        if ($e && filter_var($e, FILTER_VALIDATE_EMAIL) && !str_ends_with($e, '@devnull.facebook.com')) {
            $c = (clone $q)->whereRaw('LOWER(email) = ?', [$e])->orderBy('id')->first();
            if ($c) return $c;
        }

        return null;
    }

    /**
     * @return array{0: Customer, 1: bool} [müşteri, yeni oluşturuldu mu]
     */
    public function findOrCreate(int $projectId, ?string $fullName, ?string $phone, ?string $email, ?string $source = null): array
    {
        $email = $this->cleanEmail($email);
        $existing = $this->find($projectId, $phone, $email);

        if ($existing) {
            $this->fillBlanks($existing, $fullName, $phone, $email);
            return [$existing, false];
        }

        [$first, $last] = self::splitName($fullName);
        $customer = Customer::create([
            'project_id' => $projectId,
            'type'       => 'individual',
            'first_name' => $first ?: 'İsimsiz',
            'last_name'  => $last,
            'phone'      => $phone ? trim(preg_replace('/^p:/i', '', $phone)) : null,
            'email'      => $email,
            'source'     => $source,
        ]);

        return [$customer, true];
    }

    public function fillBlanks(Customer $c, ?string $fullName, ?string $phone, ?string $email): void
    {
        $dirty = false;
        if (!$c->email && ($email = $this->cleanEmail($email))) { $c->email = $email; $dirty = true; }
        if (!$c->phone && $phone) { $c->phone = trim(preg_replace('/^p:/i', '', $phone)); $dirty = true; }
        if ((!$c->first_name || $c->first_name === 'İsimsiz') && $fullName) {
            [$first, $last] = self::splitName($fullName);
            $c->first_name = $first;
            if (!$c->last_name) $c->last_name = $last;
            $dirty = true;
        }
        if ($dirty) $c->save();
    }

    /** "Ayşe Nur Örnek" → ["Ayşe Nur", "Örnek"]; "Seda" → ["Seda", null] */
    public static function splitName(?string $fullName): array
    {
        $parts = preg_split('/\s+/u', trim((string) $fullName), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($parts) === 0) return [null, null];
        if (count($parts) === 1) return [$parts[0], null];
        $last = array_pop($parts);
        return [implode(' ', $parts), $last];
    }

    /** Meta'nın gizlenmiş e-postalarını (blackhole@devnull.facebook.com) ve geçersizleri at */
    public function cleanEmail(?string $email): ?string
    {
        if (!$email) return null;
        $e = mb_strtolower(trim($email));
        if (!filter_var($e, FILTER_VALIDATE_EMAIL) || str_ends_with($e, '@devnull.facebook.com')) return null;
        return $e;
    }
}
