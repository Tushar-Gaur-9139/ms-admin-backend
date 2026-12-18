<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->canShop() ?? false;
    }

    public function rules(): array
    {
        return [
            'request_id' => ['required', 'uuid'],
            'order_mode' => ['required', Rule::in(['cart', 'buy_now'])],
            'payment_preference' => ['required', Rule::in(['cod', 'online'])],
            'lines' => ['required', 'array', 'min:1', $this->input('order_mode') === 'buy_now' ? 'max:1' : 'max:100'],
            'lines.*' => ['required', 'array:item_id,quantity,unit_price'],
            'lines.*.item_id' => ['required', 'integer', 'min:1', 'distinct'],
            'lines.*.quantity' => ['required', 'integer', 'between:1,10000'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
            'customer.name' => ['required', 'string', 'max:255'],
            'customer' => ['required', 'array:name,phone,email,customer_type,business_name,gst_number,address_line1,city,state,pincode'],
            'customer.phone' => ['required', 'string', 'regex:/^\+?[0-9]{10,15}$/'],
            'customer.email' => ['required', 'email', 'max:255'],
            'customer.customer_type' => ['required', Rule::in(['b2c', 'b2b'])],
            'customer.business_name' => ['required_if:customer.customer_type,b2b', 'nullable', 'string', 'max:255'],
            'customer.gst_number' => ['nullable', 'string', 'max:20'],
            'customer.address_line1' => ['required', 'string', 'max:255'],
            'customer.city' => ['required', 'string', 'max:100'],
            'customer.state' => ['required', 'string', 'max:100'],
            'customer.pincode' => ['required', 'string', 'regex:/^[0-9]{6}$/'],
        ];
    }
}
