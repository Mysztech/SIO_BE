<?php

namespace App\Http\Controllers\Api\QcOutbound;

use App\Application\Contracts\Repositories\StockOutRepository;
use App\Application\QcOutbound\StockOut\UseCases\ListStockOutsUseCase;
use App\Application\QcOutbound\StockOut\UseCases\PostStockOutUseCase;
use App\Application\QcOutbound\StockOut\UseCases\ReverseStockOutExtrasUseCase;
use App\Application\QcOutbound\StockOut\UseCases\ReverseStockOutUseCase;
use App\Application\QcOutbound\StockOut\UseCases\SettleStockOutExtrasUseCase;
use App\Application\Support\ApiResponse;
use App\Application\Support\AuditLogger;
use App\Application\ReportingAudit\Reports\Services\ExportService;
use App\Domain\ReportingAudit\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\QcOutbound\StockOut\ExportStockOutRequest;
use App\Http\Requests\Api\QcOutbound\StockOut\ReverseStockOutExtrasRequest;
use App\Http\Requests\Api\QcOutbound\StockOut\ReverseStockOutRequest;
use App\Http\Requests\Api\QcOutbound\StockOut\SettleStockOutExtrasRequest;
use App\Http\Requests\Api\QcOutbound\StockOut\StockOutSerialOptionsRequest;
use App\Http\Requests\Api\QcOutbound\StockOut\StoreStockOutRequest;
use App\Http\Resources\Api\QcOutbound\StockOutResource;
use App\Models\StockItem;
use App\Models\StockOut;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StockOutController extends Controller
{
    public function __construct(
        private readonly ListStockOutsUseCase $listStockOuts,
        private readonly PostStockOutUseCase $postStockOut,
        private readonly SettleStockOutExtrasUseCase $settleStockOutExtras,
        private readonly ReverseStockOutExtrasUseCase $reverseStockOutExtras,
        private readonly ReverseStockOutUseCase $reverseStockOut,
        private readonly StockOutRepository $stockOuts,
        private readonly AuditLogger $auditLogger,
        private readonly ExportService $exportService,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', StockOut::class);

        $records = $this->listStockOuts->execute([
            'per_page' => (int) $request->integer('per_page', 15),
            'q' => trim((string) $request->query('q', '')),
        ]);

        return ApiResponse::success(
            StockOutResource::collection($records->items()),
            'Stock out records retrieved successfully.',
            meta: [
                'pagination' => [
                    'current_page' => $records->currentPage(),
                    'per_page' => $records->perPage(),
                    'total' => $records->total(),
                    'last_page' => $records->lastPage(),
                ],
            ],
        );
    }

    public function store(StoreStockOutRequest $request): JsonResponse
    {
        $this->authorize('create', StockOut::class);

        $payload = $request->validated();
        $payload['pic_id'] = (int) $request->user()->id;

        $result = $this->postStockOut->execute($payload);

        return ApiResponse::success(
            new StockOutResource($result['stock_out']),
            $result['replayed'] ? 'Stock out request already processed.' : 'Stock out posted successfully.',
            $result['replayed'] ? 200 : 201,
        );
    }

    public function show(int $id): JsonResponse
    {
        $stockOut = $this->stockOuts->findOrFail($id);
        $this->authorize('view', $stockOut);

        return ApiResponse::success(new StockOutResource($stockOut), 'Stock out retrieved successfully.');
    }

    public function settleExtras(SettleStockOutExtrasRequest $request, int $id): JsonResponse
    {
        $stockOut = $this->stockOuts->findOrFail($id);
        $this->authorize('create', StockOut::class);

        $updated = $this->settleStockOutExtras->execute(
            $stockOut,
            $request->validated(),
            (int) $request->user()->id,
        );

        return ApiResponse::success(
            new StockOutResource($updated),
            'Stock out extra items settled into the sales order successfully.',
        );
    }

    public function reverseExtras(ReverseStockOutExtrasRequest $request, int $id): JsonResponse
    {
        $stockOut = $this->stockOuts->findOrFail($id);
        $this->authorize('create', StockOut::class);

        $updated = $this->reverseStockOutExtras->execute(
            $stockOut,
            $request->validated(),
            (int) $request->user()->id,
        );

        return ApiResponse::success(
            new StockOutResource($updated),
            'Stock out extra items reversed back to stock successfully.',
        );
    }

    public function reverse(ReverseStockOutRequest $request, int $id): JsonResponse
    {
        $stockOut = $this->stockOuts->findOrFail($id);
        $this->authorize('create', StockOut::class);

        $updated = $this->reverseStockOut->execute($stockOut, $request->validated(), (int) $request->user()->id);

        return ApiResponse::success(new StockOutResource($updated), 'Stock out item(s) reversed back to stock successfully.');
    }

    public function export(ExportStockOutRequest $request): StreamedResponse
    {
        $this->authorize('viewAny', StockOut::class);

        $validated = $request->validated();
        $format = strtolower((string) ($validated['format'] ?? 'csv'));
        $filters = collect($validated)->except('format')->toArray();

        $rows = $this->exportRows($filters);
        $filename = 'stock-outs-'.now()->format('Ymd_His');

        $this->auditLogger->log(
            userId: (int) $request->user()->id,
            moduleName: 'QcOutbound',
            entityName: 'StockOutExport',
            entityId: 0,
            action: AuditAction::Export,
            newValues: ['filters' => $filters, 'filename' => $filename, 'format' => $format],
        );

        return $this->exportService->export(
            rows: $rows,
            headers: [
                'stock_out_number',
                'stock_out_date',
                'so_number',
                'customer_name',
                'status',
                'line_count',
                'total_qty_out',
                'remarks',
            ],
            filename: $filename,
            format: $format,
        );
    }

    public function serialOptions(StockOutSerialOptionsRequest $request): JsonResponse
    {
        $this->authorize('viewAny', StockOut::class);

        $filters = $request->validated();
        $perPage = (int) ($filters['per_page'] ?? 200);

        $records = StockItem::query()
            ->select(['id', 'product_id', 'serial_number'])
            ->where('is_available', true)
            ->where('current_status', 'IN_STOCK')
            ->where('qc_status', 'PASSED')
            ->withoutUnresolvedMissingItemReport()
            ->when(! empty($filters['product_id']), function (Builder $query) use ($filters): void {
                $query->where('product_id', (int) $filters['product_id']);
            })
            ->when(! empty($filters['query']), function (Builder $query) use ($filters): void {
                $query->where('serial_number', 'like', '%'.(string) $filters['query'].'%');
            })
            ->orderByDesc('id')
            ->paginate($perPage > 0 ? $perPage : 200);

        return ApiResponse::success(
            $records->items(),
            'Registered serial options retrieved successfully.',
            meta: [
                'pagination' => [
                    'current_page' => $records->currentPage(),
                    'per_page' => $records->perPage(),
                    'total' => $records->total(),
                    'last_page' => $records->lastPage(),
                ],
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, object>
     */
    private function exportRows(array $filters): Collection
    {
        $returned = DB::table('stock_out_line_items')->selectRaw('stock_out_line_id, COUNT(*) AS returned_qty')
            ->whereNull('reversed_at')->whereNotNull('returned_customer_return_line_id')->groupBy('stock_out_line_id');
        $query = DB::table('stock_out as so')
            ->leftJoin('sale_orders as sale', 'sale.id', '=', 'so.sale_order_id')
            ->leftJoin('customers as c', 'c.id', '=', 'so.customer_id')
            ->leftJoin('stock_out_lines as sol', 'sol.stock_out_id', '=', 'so.id')
            ->leftJoinSub($returned, 'returned', 'returned.stock_out_line_id', '=', 'sol.id')
            ->selectRaw('so.stock_out_number')
            ->selectRaw('so.stock_out_date')
            ->selectRaw('sale.so_number')
            ->selectRaw('c.customer_name')
            ->selectRaw('so.status')
            ->selectRaw('COUNT(sol.id) as line_count')
            ->selectRaw('COALESCE(SUM(CAST(sol.qty AS SIGNED) - CAST(sol.reversed_qty AS SIGNED) - COALESCE(returned.returned_qty, 0)), 0) as total_qty_out')
            ->selectRaw('so.remarks')
            ->groupBy(
                'so.id',
                'so.stock_out_number',
                'so.stock_out_date',
                'sale.so_number',
                'c.customer_name',
                'so.status',
                'so.remarks',
            )
            ->orderByDesc('so.id');

        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $hasStockOutInvoiceNumber = Schema::hasColumn('stock_out', 'invoice_number');
            $hasSaleOrderInvoiceNumber = Schema::hasColumn('sale_orders', 'invoice_number');

            $query->where(function ($searchQuery) use ($search, $hasStockOutInvoiceNumber, $hasSaleOrderInvoiceNumber): void {
                $searchQuery->where('so.stock_out_number', 'like', '%'.$search.'%')
                    ->orWhere('sale.so_number', 'like', '%'.$search.'%')
                    ->orWhere('c.customer_name', 'like', '%'.$search.'%')
                    ->orWhereExists(function ($productQuery) use ($search): void {
                        $productQuery->selectRaw('1')
                            ->from('stock_out_lines as sol_search')
                            ->join('products as p', 'p.id', '=', 'sol_search.product_id')
                            ->whereColumn('sol_search.stock_out_id', 'so.id')
                            ->where(function ($innerQuery) use ($search): void {
                                $innerQuery->where('p.product_code', 'like', '%'.$search.'%')
                                    ->orWhere('p.product_name', 'like', '%'.$search.'%');
                            });
                    })
                    ->orWhereExists(function ($serialQuery) use ($search): void {
                        $serialQuery->selectRaw('1')
                            ->from('stock_out_lines as sol_serial')
                            ->join('stock_out_line_items as soli', 'soli.stock_out_line_id', '=', 'sol_serial.id')
                            ->join('stock_items as si', 'si.id', '=', 'soli.stock_item_id')
                            ->whereColumn('sol_serial.stock_out_id', 'so.id')
                            ->where('si.serial_number', 'like', '%'.$search.'%');
                    });

                if ($hasStockOutInvoiceNumber) {
                    $searchQuery->orWhere('so.invoice_number', 'like', '%'.$search.'%');
                }

                if ($hasSaleOrderInvoiceNumber) {
                    $searchQuery->orWhere('sale.invoice_number', 'like', '%'.$search.'%');
                }
            });
        }

        return $query->get();
    }
}
