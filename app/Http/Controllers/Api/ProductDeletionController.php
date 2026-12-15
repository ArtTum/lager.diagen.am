<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\DeleteProductPermanentlyRequest;
use App\Services\ProductDeletionService;
use Illuminate\Http\JsonResponse;

class ProductDeletionController extends Controller
{
    public function __construct(private readonly ProductDeletionService $products) {}

    public function __invoke(DeleteProductPermanentlyRequest $request, string $product): JsonResponse
    {
        $this->products->delete($request->user(), (string) $request->ip(), (int) $product);

        return response()->json(['message' => 'Ապրանքը վերջնական ջնջվեց։']);
    }
}
