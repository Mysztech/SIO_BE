<?php

namespace App\Application\QcOutbound\StockOut\UseCases;

use App\Application\Inventory\LowStockAlertService;
use App\Application\Support\AuditLogger;
use App\Application\Support\StockBalanceUpdater;
use App\Domain\InventoryCore\Enums\MovementType;
use App\Domain\ReportingAudit\Enums\AuditAction;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** One-off correction. The ordinary entry point is restricted to isolated tests. */
class CorrectWarisanReturnedDispatchUseCase
{
    public function __construct(
        private readonly StockBalanceUpdater $balances,
        private readonly AuditLogger $audit,
        private readonly LowStockAlertService $lowStock,
    ) {}

    public function execute(int $performedBy): void
    {
        $connection = DB::connection();
        $safeSqlite = $connection->getDriverName() === 'sqlite' && $connection->getDatabaseName() === ':memory:';
        $safeMysql = $connection->getDriverName() === 'mysql' && $connection->getDatabaseName() === 'sio_codex_warisan_test_20261217'
            && $connection->getConfig('host') === '127.0.0.1' && (string) $connection->getConfig('port') === '3306'
            && ! $connection->getConfig('unix_socket') && ! $connection->getConfig('url');
        if (! app()->environment('testing') || (! $safeSqlite && ! $safeMysql)) {
            throw new RuntimeException('Prototype is restricted to the isolated local test database.');
        }
        if ($safeMysql && $connection->selectOne('SELECT @@hostname AS name')->name !== 'asya') {
            throw new RuntimeException('Prototype refused an unexpected MySQL server.');
        }

        $this->correct($performedBy);
    }

    /** Only the explicit console procedure may use this entry point. Dry runs always roll back. */
    public function executeProduction(int $performedBy, string $expectedDatabase, string $expectedServer, bool $apply = false): void
    {
        $connection = DB::connection();
        if (! app()->environment('production') || $connection->getDriverName() !== 'mysql'
            || $expectedDatabase === '' || $expectedServer === '') {
            throw new RuntimeException('Production MySQL and an explicit database and server identity are required.');
        }
        $identity = $connection->selectOne('SELECT DATABASE() AS database_name, @@hostname AS server_name');
        if ($identity->database_name !== $expectedDatabase || $identity->server_name !== $expectedServer) {
            throw new RuntimeException('Database or server identity does not match the operator-provided values.');
        }
        $tables = ['stock_out', 'stock_out_lines', 'stock_out_line_items', 'stock_items', 'stock_movements',
            'sale_orders', 'sale_order_lines', 'customer_exchanges', 'customer_exchange_lines', 'stock_balances', 'audit_logs'];
        $engines = $connection->table('information_schema.tables')->where('table_schema', $expectedDatabase)
            ->whereIn('table_name', $tables)->selectRaw('TABLE_NAME AS table_name, ENGINE AS engine')->get();
        if ($engines->count() !== count($tables) || $engines->contains(fn ($table) => strtoupper((string) $table->engine) !== 'INNODB')) {
            throw new RuntimeException('All correction tables must exist and use InnoDB for rollback.');
        }
        $connection->beginTransaction();
        try {
            $this->correct($performedBy);
            if ($apply) {
                $connection->commit();
            } else {
                $connection->rollBack();
            }
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }
    }

    private function correct(int $performedBy): void
    {
        DB::transaction(function () use ($performedBy): void {
            $fail = static function (string $message): never { throw new RuntimeException($message); };
            if (! DB::table('users')->where('id', $performedBy)->where('status', 'active')->whereIn('role', ['admin', 'staff'])->exists()) {
                $fail('An active audit user is required.');
            }
            $out = DB::table('stock_out')->where('id', 361)->lockForUpdate()->first();
            $order = DB::table('sale_orders')->where('id', 264)->lockForUpdate()->first();
            $lines = DB::table('stock_out_lines')->where('stock_out_id', 361)->lockForUpdate()->get();
            $line = $lines->firstWhere('id', 1068);
            $sale = DB::table('sale_order_lines')->where('id', 1246)->lockForUpdate()->first();
            $exchangeSale = DB::table('sale_order_lines')->where('id', 1271)->lockForUpdate()->first();
            if (! $out || $out->stock_out_number !== 'SOUT-20261216-0001' || (int) $out->sale_order_id !== 264
                || $out->status !== 'POSTED' || $out->customer_exchange_id !== null || ! $order || $order->so_number !== 'SO-20261215-0002'
                || $order->status !== 'CONFIRMED' || (int) $order->customer_id !== (int) $out->customer_id
                || ! $line || (int) $line->product_id !== 11 || (int) $line->sale_order_line_id !== 1246
                || (int) $line->qty !== 1 || (int) $line->reversed_qty !== 0 || (int) $line->settled_qty !== 0 || $line->is_extra
                || $lines->sum(fn ($row) => (int) $row->qty - (int) $row->reversed_qty) !== 10
                || ! $sale || (int) $sale->sale_order_id !== 264 || (int) $sale->product_id !== 11 || $sale->line_type !== 'SALE'
                || (int) $sale->ordered_qty !== 2 || (int) $sale->fulfilled_qty !== 1
                || ! $exchangeSale || (int) $exchangeSale->sale_order_id !== 264 || (int) $exchangeSale->product_id !== 11
                || $exchangeSale->line_type !== 'EXCHANGE' || (int) $exchangeSale->ordered_qty !== 1
                || (int) $exchangeSale->fulfilled_qty !== 0 || (float) $exchangeSale->unit_price !== 0.0) {
                $fail('Document or sales order state differs from the prototype assumptions.');
            }
            $allSaleFulfillment = DB::table('stock_out_lines')->where('sale_order_line_id', 1246)
                ->selectRaw('COALESCE(SUM(qty - reversed_qty), 0) AS quantity')->value('quantity');
            if ((int) $allSaleFulfillment !== 1 || $lines->where('product_id', 11)->count() !== 1) {
                $fail('Active dispatch totals do not match the prototype assumptions.');
            }
            if (DB::table('stock_out_line_items')->whereIn('stock_out_line_id', $lines->pluck('id'))
                ->whereNotNull('returned_customer_return_line_id')->exists()) {
                $fail('Document has existing returned links requiring reconciliation.');
            }
            $link = DB::table('stock_out_line_items')->where('id', 796)->lockForUpdate()->first();
            $returnLine = DB::table('customer_return_lines')->where('id', 67)->lockForUpdate()->first();
            $return = $returnLine ? DB::table('customer_returns')->where('id', $returnLine->customer_return_id)->lockForUpdate()->first() : null;
            $exchangeLine = DB::table('customer_exchange_lines')->where('sale_order_line_id', 1271)->lockForUpdate()->first();
            $exchange = $exchangeLine ? DB::table('customer_exchanges')->where('id', $exchangeLine->customer_exchange_id)->lockForUpdate()->first() : null;
            if (! $link || (int) $link->stock_out_line_id !== 1068 || (int) $link->stock_item_id !== 830
                || $link->reversed_at !== null || $link->returned_customer_return_line_id !== null || $link->settled_sale_order_line_id !== null
                || DB::table('stock_out_line_items')->where('stock_out_line_id', 1068)->count() !== 1
                || DB::table('stock_out_line_items')->where('stock_item_id', 830)->whereNull('reversed_at')->count() !== 1
                || ! $returnLine || (int) $returnLine->stock_item_id !== 830 || (int) $returnLine->original_stock_out_line_id !== 1068
                || (int) $returnLine->product_id !== 11 || (int) $returnLine->qty !== 1 || $returnLine->reason_for_return !== 'EXCHANGE_ITEM' || $returnLine->next_action !== 'RESTOCK'
                || ! $return || (int) $return->id !== 53 || $return->status !== 'POSTED' || (int) $return->original_stock_out_id !== 361
                || (int) $return->customer_id !== (int) $out->customer_id
                || ! $exchangeLine || (int) $exchangeLine->id !== 3 || (int) $exchangeLine->customer_return_line_id !== 67
                || (int) $exchangeLine->replacement_product_id !== 11 || (int) $exchangeLine->qty !== 1
                || $exchangeLine->replacement_stock_out_line_id !== null
                || ! $exchange || (int) $exchange->id !== 3 || (int) $exchange->customer_return_id !== (int) $return->id || (int) $exchange->sale_order_id !== 264
                || $exchange->status !== 'PENDING' || $exchange->replacement_stock_out_id !== null
                || DB::table('customer_exchange_lines')->where('customer_exchange_id', $exchange->id)->count() !== 1
                || DB::table('stock_out_lines')->where('sale_order_line_id', 1271)->exists()
                || DB::table('stock_out')->where('customer_exchange_id', $exchange->id)->exists()) {
                $fail('Return or exchange linkage differs from the prototype assumptions.');
            }
            $items = DB::table('stock_items')->whereIn('serial_number', ['ZY2636A01344', 'ZY2636A01386', 'ZY2636A01384'])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('serial_number');
            if ($items->count() !== 3 || (int) ($items['ZY2636A01344']->id ?? 0) !== 830) {
                $fail('Serial identities do not match.');
            }
            foreach ($items as $item) {
                if ((int) $item->product_id !== 11 || $item->current_status !== 'IN_STOCK' || ! $item->is_available || $item->qc_status !== 'PASSED'
                    || DB::table('missing_item_reports')->where('stock_item_id', $item->id)->whereIn('status', ['OPEN', 'INVESTIGATING'])->exists()) {
                    $fail('A selected serial is not eligible.');
                }
            }
            $originalMovements = DB::table('stock_movements')->where('stock_item_id', 830)->orderBy('id')->lockForUpdate()->get();
            $receiptMovement = $originalMovements->firstWhere('id', 3042);
            $qcMovement = $originalMovements->firstWhere('id', 3054);
            $dispatch = $originalMovements->firstWhere('id', 3143);
            $restock = $originalMovements->firstWhere('id', 3146);
            if ($originalMovements->pluck('id')->map(fn ($id) => (int) $id)->all() !== [3042, 3054, 3143, 3146]
                || ! $receiptMovement || $receiptMovement->movement_type !== 'STOCK_IN' || $receiptMovement->reference_table !== 'stock_in_lines' || (int) $receiptMovement->reference_id !== 386
                || ! $qcMovement || $qcMovement->movement_type !== 'QC_PASS' || $qcMovement->reference_table !== 'qc_items' || (int) $qcMovement->reference_id !== 834
                || ! $dispatch || $dispatch->movement_type !== 'STOCK_OUT' || $dispatch->reference_table !== 'stock_out_line_items'
                || (int) $dispatch->reference_id !== 796 || $dispatch->from_status !== 'IN_STOCK' || $dispatch->to_status !== 'DELIVERED'
                || (int) $dispatch->qty_out !== 1 || (int) $dispatch->qty_in !== 0
                || ! $restock || $restock->movement_type !== 'CUSTOMER_RETURN' || $restock->reference_table !== 'customer_return_lines'
                || (int) $restock->reference_id !== 67 || $restock->from_status !== 'DELIVERED' || $restock->to_status !== 'IN_STOCK'
                || (int) $restock->qty_in !== 1 || (int) $restock->qty_out !== 0
                || (int) $originalMovements->last()->id !== 3146
                || (int) DB::table('stock_movements')->where('stock_item_id', 830)->orderByDesc('movement_datetime')->orderByDesc('id')->value('id') !== 3146) {
                $fail('Movement history differs from the verified dispatch and return.');
            }
            foreach (['ZY2636A01386', 'ZY2636A01384'] as $serial) {
                $item = $items[$serial];
                $receipt = DB::table('stock_in_lines')->join('stock_in', 'stock_in.id', '=', 'stock_in_lines.stock_in_id')
                    ->where('stock_in_lines.id', $item->stock_in_line_id)->select('stock_in.id', 'stock_in.stock_in_number')->first();
                $last = DB::table('stock_movements')->where('stock_item_id', $item->id)->orderByDesc('id')->first();
                $lastByTime = DB::table('stock_movements')->where('stock_item_id', $item->id)->orderByDesc('movement_datetime')->orderByDesc('id')->first();
                if (! $receipt || (int) $receipt->id !== 221 || $receipt->stock_in_number !== 'SIN-20261216-0004'
                    || ! $last || $last->to_status !== 'IN_STOCK' || (int) $lastByTime?->id !== (int) $last->id
                    || DB::table('stock_out_line_items')->where('stock_item_id', $item->id)->whereNull('reversed_at')->exists()) {
                    $fail('Replacement serial is not eligible.');
                }
            }
            $beforeLowStock = $this->lowStock->snapshotForProducts([11]);
            // Link the original dispatch to its existing return; do not create an inbound or reversal movement.
            DB::table('stock_out_line_items')->where('id', 796)->update(['returned_customer_return_line_id' => 67, 'updated_at' => now()]);
            DB::table('stock_out_lines')->where('id', 1068)->update(['qty' => 2, 'updated_at' => now()]);
            $exchangeStockOutLineId = DB::table('stock_out_lines')->insertGetId([
                'stock_out_id' => 361, 'sale_order_line_id' => 1271, 'product_id' => 11, 'qty' => 1,
                'is_extra' => false, 'settled_qty' => 0, 'reversed_qty' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach (['ZY2636A01386' => 1068, 'ZY2636A01384' => $exchangeStockOutLineId] as $serial => $stockOutLineId) {
                $item = $items[$serial];
                $linkId = DB::table('stock_out_line_items')->insertGetId(['stock_out_line_id' => $stockOutLineId, 'stock_item_id' => $item->id, 'created_at' => now(), 'updated_at' => now()]);
                DB::table('stock_items')->where('id', $item->id)->update(['current_status' => 'DELIVERED', 'is_available' => false, 'last_movement_at' => now(), 'updated_at' => now()]);
                StockMovement::query()->create([
                    'movement_datetime' => now(), 'product_id' => 11, 'stock_item_id' => $item->id,
                    'movement_type' => MovementType::StockOut, 'reference_table' => 'stock_out_line_items', 'reference_id' => $linkId,
                    'qty_in' => 0, 'qty_out' => 1, 'from_status' => 'IN_STOCK', 'to_status' => 'DELIVERED',
                    'performed_by' => $performedBy, 'remarks' => 'Correct dispatch assignment for SOUT-20261216-0001.',
                ]);
            }
            DB::table('sale_order_lines')->where('id', 1246)->update(['fulfilled_qty' => 2, 'updated_at' => now()]);
            DB::table('sale_order_lines')->where('id', 1271)->update(['fulfilled_qty' => 1, 'updated_at' => now()]);
            DB::table('customer_exchange_lines')->where('id', $exchangeLine->id)->update(['replacement_stock_out_line_id' => $exchangeStockOutLineId, 'updated_at' => now()]);
            DB::table('customer_exchanges')->where('id', $exchange->id)->update(['replacement_stock_out_id' => 361, 'status' => 'DISPATCHED', 'updated_at' => now()]);
            DB::table('stock_out')->where('id', 361)->update(['customer_exchange_id' => $exchange->id, 'updated_at' => now()]);
            $activeLines = DB::table('stock_out_lines as sol')->where('sol.stock_out_id', 361)
                ->selectRaw('sol.product_id, sol.qty - sol.reversed_qty - (SELECT COUNT(*) FROM stock_out_line_items AS sli WHERE sli.stock_out_line_id = sol.id AND sli.reversed_at IS NULL AND sli.returned_customer_return_line_id IS NOT NULL) AS active_qty')->get();
            if ((int) $activeLines->sum('active_qty') !== 11 || (int) $activeLines->where('product_id', 11)->sum('active_qty') !== 2) {
                $fail('Corrected document active quantities are not the expected 11 total and 2 ZTPW.');
            }
            $hasUnfulfilled = DB::table('sale_order_lines')->where('sale_order_id', 264)->whereColumn('fulfilled_qty', '<', 'ordered_qty')->exists();
            if (! $hasUnfulfilled) {
                DB::table('sale_orders')->where('id', 264)->update(['status' => 'FULFILLED', 'updated_at' => now()]);
            }
            $this->balances->recomputeForProducts([11]);
            $this->lowStock->notifyStatusTransitions($beforeLowStock, [11], $performedBy);
            $this->audit->log($performedBy, 'QcOutbound', 'StockOut', 361, AuditAction::Update,
                oldValues: ['line_id' => 1068, 'historical_returned_stock_item_id' => 830, 'sale_fulfilled_qty' => 1, 'exchange_fulfilled_qty' => 0],
                newValues: ['sale_stock_out_line_id' => 1068, 'sale_stock_item_id' => (int) $items['ZY2636A01386']->id, 'exchange_stock_item_id' => (int) $items['ZY2636A01384']->id,
                    'sale_fulfilled_qty' => 2, 'returned_link_id' => 796, 'existing_customer_return_movement_id' => 3146,
                    'customer_return_line_id' => 67, 'exchange_sale_line_id' => 1271, 'exchange_stock_out_line_id' => $exchangeStockOutLineId, 'reason' => 'Correct dispatch assignment; existing customer return preserved.']);
        });
    }
}
