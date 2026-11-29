<?php

namespace App\Services\Account;

use App\Models\Address;
use App\Models\ShippingArea;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * A customer's saved addresses. Every method is scoped to that customer:
 * another customer's address id is a 404, never a change. Shared by the
 * site (My account → Addresses) and the API.
 */
class AddressBook
{
    public const MAX = 20;

    public function list(User $user): array
    {
        return $user->addresses()->with(['governorate', 'shippingArea'])->latest('is_default')->latest('id')->get()
            ->map(fn (Address $a): array => [
                'id' => $a->getKey(),
                'label' => $a->label,
                'is_default' => $a->is_default,
                'deliverable' => (bool) ($a->shippingArea?->is_active && $a->governorate?->is_active),
                'fields' => $a->only(['label', 'first_name', 'last_name', 'phone', 'shipping_area_id', 'street', 'building', 'floor', 'apartment', 'landmark']) + ['governorate_id' => $a->governorate_id],
                'area' => $a->shippingArea?->name.', '.$a->governorate?->name,
            ])
            ->values()
            ->all();
    }

    /** @return Address|null null when the customer already has the most addresses allowed */
    public function add(User $user, array $fields): ?Address
    {
        if ($user->addresses()->count() >= self::MAX) {
            return null;
        }

        return $user->addresses()->create($this->withGovernorate($fields) + ['is_default' => ! $user->addresses()->exists()]);
    }

    public function update(User $user, int $id, array $fields): Address
    {
        $address = $this->own($user, $id);
        $address->update($this->withGovernorate($fields));

        return $address;
    }

    public function remove(User $user, int $id): void
    {
        $address = $this->own($user, $id);

        DB::transaction(function () use ($user, $address): void {
            $address->delete();

            if ($address->is_default) {
                $user->addresses()->latest('id')->first()?->update(['is_default' => true]);
            }
        });
    }

    public function makeDefault(User $user, int $id): void
    {
        $address = $this->own($user, $id);

        DB::transaction(function () use ($user, $address): void {
            $user->addresses()->update(['is_default' => false]);
            $address->update(['is_default' => true]);
        });
    }

    private function own(User $user, int $id): Address
    {
        return $user->addresses()->whereKey($id)->firstOrFail();
    }

    /** The governorate always follows the area, never the client. */
    private function withGovernorate(array $fields): array
    {
        $fields['governorate_id'] = ShippingArea::query()->whereKey($fields['shipping_area_id'])->value('governorate_id');

        return $fields;
    }
}
