<?php

namespace Modules\Customers\Services;

use Modules\Customers\Models\Customer;
use Modules\Customers\Models\Site;

/**
 * Regeln rund um Kunden und Standard-Standorte, gemeinsam genutzt von Oberfläche und Cybertools-Abgleich.
 */
class CustomerDirectory
{
    /** Lokale Kunden: ausdrücklich per PORTFLOW_ALLOW_LOCAL_CUSTOMERS oder solange Cybertools aus ist */
    public static function localCustomersAllowed(): bool
    {
        $setting = config('portflow.allow_local_customers');
        if ($setting !== null && $setting !== '') {
            return filter_var($setting, FILTER_VALIDATE_BOOLEAN);
        }

        return ! config('cybertools.enabled');
    }

    /**
     * Standard-Standort aus der Kundenanschrift anlegen bzw. abgleichen. Ein von Hand geänderter
     * Standort (source = manual) wird nicht überschrieben.
     */
    public function ensurePrimarySite(Customer $customer): ?Site
    {
        $site = $customer->primarySite()->first();
        $address = collect($customer->only(Site::ADDRESS_FIELDS));

        if (! $site) {
            if ($customer->sites()->exists()) {
                return null; // Standorte gibt es schon, aber keiner ist Standard → nichts erzwingen
            }
            if ($address->filter(fn ($v) => $v !== null && $v !== '')->isEmpty()) {
                return null; // keine Anschrift → kein Standort
            }

            return $customer->sites()->create($address->all() + [
                'name' => $customer->city ? __('Hauptstandort :city', ['city' => $customer->city]) : __('Hauptstandort'),
                'is_primary' => true,
                'source' => Site::SOURCE_CUSTOMER_ADDRESS,
            ]);
        }

        if ($site->source === Site::SOURCE_CUSTOMER_ADDRESS) {
            $site->fill($address->all())->save();
        }

        return $site;
    }

    /** Genau ein Standard-Standort je Kunde */
    public function makePrimary(Site $site): void
    {
        Site::query()->where('customer_id', $site->customer_id)->whereKeyNot($site->getKey())->update(['is_primary' => false]);
        $site->forceFill(['is_primary' => true])->save();
    }
}
