<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\DeletePurchaseOrderRequest;
use App\Http\Requests\Api\PurchaseOptionsRequest;
use App\Http\Requests\Api\StorePurchaseOrderRequest;
use App\Http\Requests\Api\StoreReceiptRequest;
use App\Http\Requests\Api\UpdatePurchaseOrderRequest;
use App\Services\PurchaseOrderEditService;
use App\Services\PurchaseOrderPdfService;
use App\Services\PurchasingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PurchaseController extends Controller
{
    public function __construct(private readonly PurchasingService $purchasing) {}

    public function options(PurchaseOptionsRequest $request, string $kind): JsonResponse
    {
        $filters = $request->validated();
        $approvalOrderId = isset($filters['approval_order_id']) ? (int) $filters['approval_order_id'] : null;

        return response()->json(['data' => $this->purchasing->options($kind, $request->user(), $approvalOrderId)]);
    }

    public function store(StorePurchaseOrderRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->purchasing->createOrder($request->user(), (string) $request->ip(), $request->validated())], 201);
    }

    public function edit(Request $request, string $order, PurchaseOrderEditService $editor): JsonResponse
    {
        return response()->json(['data' => $editor->details((int) $order, $request->user())]);
    }

    public function update(UpdatePurchaseOrderRequest $request, string $order, PurchaseOrderEditService $editor): JsonResponse
    {
        $editor->update((int) $order, $request->user(), (string) $request->ip(), $request->validated());

        return response()->json(['message' => 'Գնման պատվերի փոփոխությունները պահպանվեցին։']);
    }

    public function downloadPdf(string $order, PurchaseOrderPdfService $pdfs): Response
    {
        return $pdfs->download($this->purchasing->document((int) $order));
    }

    public function approve(Request $request, string $order): JsonResponse
    {
        $this->purchasing->approve((int) $order, $request->user(), (string) $request->ip());

        return response()->json(['message' => 'Գնման պատվերը հաստատվեց։']);
    }

    public function destroy(DeletePurchaseOrderRequest $request, string $order): JsonResponse
    {
        $this->purchasing->delete((int) $order, $request->user(), (string) $request->ip());

        return response()->json(['message' => 'Գնման պատվերը ջնջվեց։']);
    }

    public function discard(DeletePurchaseOrderRequest $request, string $order): JsonResponse
    {
        $this->purchasing->delete((int) $order, $request->user(), (string) $request->ip(), pendingOnly: true);

        return response()->json(['message' => 'Գնման պատվերը ջնջվեց։']);
    }

    public function receiptLots(Request $request, string $order): JsonResponse
    {
        return response()->json(['data' => $this->purchasing->receiptLots((int) $order, $request->user())]);
    }

    public function receive(StoreReceiptRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->purchasing->receive($request->user(), (string) $request->ip(), $request->validated())], 201);
    }

    public function receiptDetails(string $receipt): JsonResponse
    {
        return response()->json(['data' => $this->purchasing->receiptDetails((int) $receipt)]);
    }
}
