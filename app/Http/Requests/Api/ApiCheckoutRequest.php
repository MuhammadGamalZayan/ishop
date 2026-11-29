<?php

namespace App\Http\Requests\Api;

use App\Http\Requests\Shop\CheckoutRequest;

/** The website's checkout rules, with cash on delivery as the only method in the app for now. */
class ApiCheckoutRequest extends CheckoutRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['payment_method' => ['required', 'in:cod']] + parent::rules();
    }
}
