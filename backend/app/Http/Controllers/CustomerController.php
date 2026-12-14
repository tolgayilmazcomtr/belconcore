<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Lead;
use App\Models\Offer;
use App\Models\Unit;
use App\Http\Resources\CustomerResource;
use App\Services\Crm\PhoneNormalizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerController extends Controller
{
    public function index(Request $request)
    {
        $query = Customer::query()->withCount(['leads', 'offers']);

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                  ->orWhere('last_name', 'like', "%{$search}%")
                  ->orWhere('company_name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%");
                if ($frag = PhoneNormalizer::searchFragment($search)) {
                    $q->orWhere('phone_normalized', 'like', "%{$frag}%");
                }
            });
        }

        $query->orderByDesc('id');

        // Geriye dönük uyumluluk: sayfa parametresi verilmezse tüm liste döner (müşteri seçim kutuları).
        if ($request->has('per_page') || $request->has('page')) {
            return CustomerResource::collection($query->paginate($this->perPage($request, 50, 500)));
        }
        return CustomerResource::collection($query->get());
    }

    /**
     * Aynı telefon (normalize) veya aynı e-postaya sahip müşteri grupları.
     */
    public function duplicates(Request $request)
    {
        $projectId = $this->projectId($request);
        $groups = [];

        $byPhone = Customer::query()->whereNotNull('phone_normalized')
            ->select('phone_normalized')->groupBy('phone_normalized')->havingRaw('COUNT(*) > 1')
            ->pluck('phone_normalized');
        foreach ($byPhone as $phone) {
            $groups[] = ['match' => 'phone', 'key' => $phone,
                'customers' => CustomerResource::collection(Customer::withCount(['leads', 'offers'])->where('phone_normalized', $phone)->orderBy('id')->get())];
        }

        $byEmail = Customer::query()->whereNotNull('email')->where('email', '!=', '')
            ->selectRaw('LOWER(email) as e')->groupByRaw('LOWER(email)')->havingRaw('COUNT(*) > 1')
            ->pluck('e');
        foreach ($byEmail as $email) {
            $list = Customer::withCount(['leads', 'offers'])->whereRaw('LOWER(email) = ?', [$email])->orderBy('id')->get();
            // Telefon grubunda zaten yakalananları tekrar gösterme
            if ($list->pluck('phone_normalized')->filter()->unique()->count() === 1 && $list->every(fn($c) => $c->phone_normalized)) continue;
            $groups[] = ['match' => 'email', 'key' => $email, 'customers' => CustomerResource::collection($list)];
        }

        return response()->json(['data' => $groups, 'project_id' => $projectId]);
    }

    /**
     * Müşterileri birleştirir: merge_ids'teki müşterilerin lead, teklif ve daire bağlantıları keep_id'ye taşınır.
     */
    public function merge(Request $request)
    {
        $data = $request->validate([
            'keep_id'     => 'required|integer',
            'merge_ids'   => 'required|array|min:1',
            'merge_ids.*' => 'integer|different:keep_id',
        ]);

        $keep = Customer::findOrFail($data['keep_id']);
        $others = Customer::whereIn('id', $data['merge_ids'])->get();
        abort_if($others->isEmpty(), 404, 'Birleştirilecek müşteri bulunamadı.');

        DB::transaction(function () use ($keep, $others) {
            foreach ($others as $o) {
                Lead::withoutGlobalScopes()->where('customer_id', $o->id)->update(['customer_id' => $keep->id]);
                Offer::withoutGlobalScopes()->where('customer_id', $o->id)->update(['customer_id' => $keep->id]);
                Unit::withoutGlobalScopes()->where('customer_id', $o->id)->update(['customer_id' => $keep->id]);

                foreach (['first_name', 'last_name', 'company_name', 'email', 'phone', 'tax_office', 'tax_number',
                          'address', 'city', 'district', 'country', 'source', 'notes'] as $f) {
                    if (($keep->{$f} === null || $keep->{$f} === '') && $o->{$f}) $keep->{$f} = $o->{$f};
                }
                $o->delete();
            }
            $keep->save();
        });

        return new CustomerResource($keep->loadCount(['leads', 'offers']));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'type' => 'required|in:individual,corporate',
            'first_name' => 'nullable|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'company_name' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:255',
            'tax_office' => 'nullable|string|max:255',
            'tax_number' => 'nullable|string|max:255',
            'address' => 'nullable|string',
            'city' => 'nullable|string|max:255',
            'district' => 'nullable|string|max:255',
            'country' => 'nullable|string|max:255',
        ]);

        $data['project_id'] = $request->active_project_id;

        $customer = Customer::create($data);

        return new CustomerResource($customer);
    }

    public function show(Customer $customer)
    {
        $customer->loadCount(['leads', 'offers']);
        return new CustomerResource($customer);
    }

    public function update(Request $request, Customer $customer)
    {
        $data = $request->validate([
            'type' => 'nullable|in:individual,corporate',
            'first_name' => 'nullable|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'company_name' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:255',
            'tax_office' => 'nullable|string|max:255',
            'tax_number' => 'nullable|string|max:255',
            'address' => 'nullable|string',
            'city' => 'nullable|string|max:255',
            'district' => 'nullable|string|max:255',
            'country' => 'nullable|string|max:255',
        ]);

        $customer->update($data);

        return new CustomerResource($customer);
    }

    public function destroy(Customer $customer)
    {
        $customer->delete();
        return response()->noContent();
    }
}
