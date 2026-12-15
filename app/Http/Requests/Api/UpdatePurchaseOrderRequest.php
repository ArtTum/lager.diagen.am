<?php

namespace App\Http\Requests\Api;

class UpdatePurchaseOrderRequest extends StorePurchaseOrderRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'revision' => ['required', 'string', 'size:64'],
            'items.*.id' => ['sometimes', 'integer', 'min:1', 'distinct'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
        ];
    }
}
