<?php

namespace Modules\Network\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\IpRange;
use Modules\Network\Models\Vlan;

/** VLANs und IP-Bereiche eines Kunden */
class AddressingController extends Controller
{
    public function vlans(Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);

        return response()->json(['data' => Vlan::query()->where('customer_id', $customer->id)->with('ipRanges')->orderBy('vid')->get()->map(fn ($v) => $this->vlanJson($v))]);
    }

    public function storeVlan(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('editNetwork', $customer);
        $vlan = Vlan::create($this->vlanRules($request, $customer) + ['customer_id' => $customer->id]);

        return response()->json(['data' => $this->vlanJson($vlan->load('ipRanges'))], 201);
    }

    public function updateVlan(Request $request, Vlan $vlan): JsonResponse
    {
        $this->authorize('update', $vlan);
        $vlan->update($this->vlanRules($request, $vlan->customer, $vlan));

        return response()->json(['data' => $this->vlanJson($vlan->load('ipRanges'))]);
    }

    public function destroyVlan(Vlan $vlan): JsonResponse
    {
        return $this->destroy($vlan);
    }

    public function ipRanges(Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);

        return response()->json(['data' => IpRange::query()->where('customer_id', $customer->id)->with('vlan')->orderBy('cidr')->get()->map(fn ($r) => $this->rangeJson($r))]);
    }

    public function storeIpRange(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('editNetwork', $customer);
        $range = IpRange::create($this->rangeRules($request, $customer) + ['customer_id' => $customer->id]);

        return response()->json(['data' => $this->rangeJson($range->load('vlan'))], 201);
    }

    public function updateIpRange(Request $request, IpRange $range): JsonResponse
    {
        $this->authorize('update', $range);
        $range->update($this->rangeRules($request, $range->customer, $range));

        return response()->json(['data' => $this->rangeJson($range->load('vlan'))]);
    }

    public function destroyIpRange(IpRange $range): JsonResponse
    {
        return $this->destroy($range);
    }

    private function destroy(Model $model): JsonResponse
    {
        $this->authorize('delete', $model);
        $model->delete();

        return response()->json(null, 204);
    }

    private function vlanRules(Request $request, Customer $customer, ?Vlan $current = null): array
    {
        $req = $current ? 'sometimes' : 'required';

        return $request->validate([
            'vid' => [$req, 'integer', 'between:1,4094', Rule::unique('vlans')->where('customer_id', $customer->id)
                ->where('site_id', $request->input('site_id', $current?->site_id))->ignore($current?->id)],
            'name' => [$req, 'string', 'max:255'],
            'site_id' => ['nullable', 'uuid', Rule::exists('sites', 'id')->where('customer_id', $customer->id)],
            'description' => ['nullable', 'string', 'max:5000'],
            'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ], ['vid.unique' => 'Diese VLAN-ID gibt es am Standort schon.']);
    }

    private function rangeRules(Request $request, Customer $customer, ?IpRange $current = null): array
    {
        $data = $request->validate([
            'cidr' => [$current ? 'sometimes' : 'required', 'string', 'max:49', function ($a, $v, $fail) {
                if (! self::validCidr($v)) {
                    $fail('Ungültiges Netz (z. B. 192.168.10.0/24).');
                }
            }],
            'name' => ['nullable', 'string', 'max:255'],
            'site_id' => ['nullable', 'uuid', Rule::exists('sites', 'id')->where('customer_id', $customer->id)],
            'vlan_id' => ['nullable', 'uuid', Rule::exists('vlans', 'id')->where('customer_id', $customer->id)],
            'gateway' => ['nullable', 'ip'],
            'dns_servers' => ['nullable', 'string', 'max:255'],
            'dns_zone' => ['nullable', 'string', 'max:255'],
            'dhcp_server' => ['nullable', 'ip'],
            'dhcp_start' => ['nullable', 'ip'],
            'dhcp_end' => ['nullable', 'ip'],
        ]);
        if (isset($data['cidr'])) {
            [$ip, $bits] = explode('/', $data['cidr']);
            $data['cidr'] = inet_ntop(inet_pton($ip)).'/'.(int) $bits;
        }

        return $data;
    }

    public static function validCidr(?string $value): bool
    {
        if (! is_string($value) || ! preg_match('#^([0-9a-fA-F:.]+)/(\d{1,3})$#', $value, $m) || ! filter_var($m[1], FILTER_VALIDATE_IP)) {
            return false;
        }

        return (int) $m[2] <= (str_contains($m[1], ':') ? 128 : 32);
    }

    private function vlanJson(Vlan $v): array
    {
        return [
            'id' => $v->id, 'customer_id' => $v->customer_id, 'site_id' => $v->site_id, 'vid' => $v->vid, 'name' => $v->name,
            'description' => $v->description, 'color' => $v->color, 'source' => $v->source,
            'ip_ranges' => $v->relationLoaded('ipRanges') ? $v->ipRanges->map(fn ($r) => ['id' => $r->id, 'cidr' => $r->cidr, 'name' => $r->name]) : [],
        ];
    }

    private function rangeJson(IpRange $r): array
    {
        return $r->only(['id', 'customer_id', 'site_id', 'vlan_id', 'name', 'cidr', 'gateway', 'dns_servers', 'dns_zone', 'dhcp_server', 'dhcp_start', 'dhcp_end', 'source'])
            + ['vlan' => $r->vlan ? ['id' => $r->vlan->id, 'vid' => $r->vlan->vid, 'name' => $r->vlan->name] : null];
    }
}
