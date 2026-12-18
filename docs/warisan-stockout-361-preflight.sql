-- Read-only preflight for SOUT-20261216-0001. Run using a SELECT-only account
-- against the verified production database; do not infer success from empty rows.
SET TRANSACTION ISOLATION LEVEL REPEATABLE READ;
START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY;

SELECT DATABASE() AS database_name, VERSION() AS mysql_version,
       @@hostname AS server_name, @@transaction_isolation AS transaction_isolation;

SELECT table_name, engine FROM information_schema.tables
WHERE table_schema = DATABASE() AND table_name IN
  ('stock_out', 'stock_out_lines', 'stock_out_line_items', 'stock_items',
   'stock_movements', 'stock_balances', 'sale_orders', 'sale_order_lines', 'audit_logs')
ORDER BY table_name;

SELECT o.id, o.stock_out_number, o.stock_out_date, o.status, o.customer_id,
       c.customer_name, o.sale_order_id, s.so_number, s.status AS sales_order_status,
       o.quick_stock_out_id, o.customer_exchange_id
FROM stock_out o JOIN customers c ON c.id = o.customer_id
LEFT JOIN sale_orders s ON s.id = o.sale_order_id WHERE o.id = 361;

SELECT l.id, l.product_id, p.product_code, p.product_name, l.sale_order_line_id,
       l.qty, l.reversed_qty, l.settled_qty, l.is_extra,
       CAST(l.qty AS SIGNED) - CAST(l.reversed_qty AS SIGNED) AS active_qty,
       l.quick_stock_out_line_id
FROM stock_out_lines l JOIN products p ON p.id = l.product_id
WHERE l.stock_out_id = 361 ORDER BY l.id;

SELECT COALESCE(SUM(CAST(qty AS SIGNED) - CAST(reversed_qty AS SIGNED)), 0) AS active_total
FROM stock_out_lines WHERE stock_out_id = 361;

SELECT li.id AS line_item_id, li.stock_out_line_id, li.stock_item_id,
       i.serial_number, li.reversed_at, li.settled_sale_order_line_id, li.quick_stock_out_line_item_id
FROM stock_out_line_items li JOIN stock_items i ON i.id = li.stock_item_id
JOIN stock_out_lines l ON l.id = li.stock_out_line_id
WHERE l.stock_out_id = 361 ORDER BY l.id, li.id;

SELECT i.id, i.serial_number, i.product_id, p.product_code, p.product_name,
       i.current_status, i.is_available, i.qc_status, i.last_movement_at,
       i.stock_in_line_id, il.stock_in_id, si.stock_in_number
FROM stock_items i JOIN products p ON p.id = i.product_id
JOIN stock_in_lines il ON il.id = i.stock_in_line_id JOIN stock_in si ON si.id = il.stock_in_id
WHERE i.serial_number IN ('ZY2636A01344','ZY2636A01386','ZY2636A01384','ZY2636A01419','ZY2636A01382')
ORDER BY i.serial_number;

SELECT i.serial_number, q.id, q.result, q.checked_at, q.qc_document_id
FROM qc_items q JOIN stock_items i ON i.id = q.stock_item_id
WHERE i.serial_number IN ('ZY2636A01344','ZY2636A01386','ZY2636A01384','ZY2636A01419','ZY2636A01382')
ORDER BY i.serial_number, q.checked_at, q.id;

SELECT i.serial_number, m.id, m.movement_datetime, m.movement_type, m.reference_table,
       m.reference_id, m.qty_in, m.qty_out, m.from_status, m.to_status, m.performed_by, m.remarks
FROM stock_movements m JOIN stock_items i ON i.id = m.stock_item_id
WHERE i.serial_number IN ('ZY2636A01344','ZY2636A01386','ZY2636A01384','ZY2636A01419','ZY2636A01382')
ORDER BY i.serial_number, m.movement_datetime, m.id;

SELECT i.serial_number, o.id AS stock_out_id, o.stock_out_number, l.id AS line_id,
       l.sale_order_line_id, li.id AS line_item_id, li.reversed_at, li.settled_sale_order_line_id
FROM stock_out_line_items li JOIN stock_items i ON i.id = li.stock_item_id
JOIN stock_out_lines l ON l.id = li.stock_out_line_id JOIN stock_out o ON o.id = l.stock_out_id
WHERE i.serial_number IN ('ZY2636A01344','ZY2636A01386','ZY2636A01384','ZY2636A01419','ZY2636A01382')
ORDER BY i.serial_number, li.id;

SELECT s.id, s.so_number, s.customer_id, s.status, l.id AS line_id, l.product_id,
       p.product_code, l.line_type, l.source_stock_out_line_id, l.ordered_qty,
       l.fulfilled_qty, CAST(l.ordered_qty AS SIGNED) - CAST(l.fulfilled_qty AS SIGNED) AS remaining_qty
FROM sale_orders s JOIN sale_order_lines l ON l.sale_order_id = s.id JOIN products p ON p.id = l.product_id
WHERE s.so_number = 'SO-20261215-0002' ORDER BY l.id;

SELECT l.sale_order_line_id, o.id AS stock_out_id, l.id AS line_id, l.qty, l.reversed_qty, l.settled_qty
FROM stock_out_lines l JOIN stock_out o ON o.id = l.stock_out_id
WHERE l.sale_order_line_id IN (SELECT id FROM sale_order_lines WHERE sale_order_id =
  (SELECT sale_order_id FROM stock_out WHERE id = 361)) ORDER BY l.sale_order_line_id, l.id;

SELECT b.* FROM stock_balances b JOIN products p ON p.id = b.product_id WHERE p.product_code = 'ZTPW';
SELECT i.current_status, i.is_available, i.qc_status, COUNT(*) AS qty
FROM stock_items i JOIN products p ON p.id = i.product_id WHERE p.product_code = 'ZTPW'
GROUP BY i.current_status, i.is_available, i.qc_status ORDER BY i.current_status, i.is_available, i.qc_status;
SELECT m.movement_type, m.from_status, m.to_status, SUM(m.qty_in) AS qty_in, SUM(m.qty_out) AS qty_out
FROM stock_movements m JOIN products p ON p.id = m.product_id
WHERE p.product_code = 'ZTPW' AND m.stock_item_id IS NULL
GROUP BY m.movement_type, m.from_status, m.to_status;
SELECT r.status, SUM(r.missing_qty) AS missing_qty FROM missing_item_reports r
JOIN products p ON p.id = r.product_id WHERE p.product_code = 'ZTPW' AND r.stock_item_id IS NULL
GROUP BY r.status;

SELECT r.* FROM customer_return_lines r LEFT JOIN stock_items i ON i.id = r.stock_item_id
WHERE i.serial_number IN ('ZY2636A01344','ZY2636A01386','ZY2636A01384','ZY2636A01419','ZY2636A01382')
   OR r.original_stock_out_line_id IN (SELECT id FROM stock_out_lines WHERE stock_out_id = 361);
SELECT e.* FROM customer_exchange_lines e
WHERE e.replacement_stock_out_line_id IN (SELECT id FROM stock_out_lines WHERE stock_out_id = 361)
   OR e.sale_order_line_id IN (SELECT sale_order_line_id FROM stock_out_lines WHERE stock_out_id = 361);
-- Trace the known exchange line to its exact return line and original serial.
SELECT ce.id AS exchange_id, ce.status AS exchange_status, ce.sale_order_id,
       ce.replacement_stock_out_id, el.id AS exchange_line_id, el.sale_order_line_id,
       el.customer_return_line_id, el.replacement_product_id, el.qty AS exchange_qty,
       el.replacement_stock_out_line_id, cr.id AS customer_return_id,
       cr.status AS return_status, cr.original_stock_out_id, crl.original_stock_out_line_id,
       crl.stock_item_id AS returned_stock_item_id, i.serial_number AS returned_serial,
       crl.product_id AS returned_product_id, crl.qty AS returned_qty, crl.next_action
FROM customer_exchange_lines el
JOIN customer_exchanges ce ON ce.id = el.customer_exchange_id
JOIN customer_return_lines crl ON crl.id = el.customer_return_line_id
JOIN customer_returns cr ON cr.id = crl.customer_return_id
LEFT JOIN stock_items i ON i.id = crl.stock_item_id
WHERE el.sale_order_line_id = 1271 OR crl.stock_item_id = 830 OR ce.sale_order_id = 264
ORDER BY ce.id, el.id;
SELECT r.* FROM repairs r JOIN stock_items i ON i.id = r.stock_item_id
WHERE i.serial_number IN ('ZY2636A01344','ZY2636A01386','ZY2636A01384','ZY2636A01419','ZY2636A01382');
SELECT r.* FROM return_to_supplier_lines r JOIN stock_items i ON i.id = r.stock_item_id
WHERE i.serial_number IN ('ZY2636A01344','ZY2636A01386','ZY2636A01384','ZY2636A01419','ZY2636A01382');
SELECT l.* FROM internal_stock_movement_lines l JOIN stock_items i ON i.id = l.stock_item_id
WHERE i.serial_number IN ('ZY2636A01344','ZY2636A01386','ZY2636A01384','ZY2636A01419','ZY2636A01382');
SELECT t.* FROM stocktake_line_items t JOIN stock_items i ON i.id = t.stock_item_id
WHERE i.serial_number IN ('ZY2636A01344','ZY2636A01386','ZY2636A01384','ZY2636A01419','ZY2636A01382');
SELECT r.* FROM missing_item_reports r JOIN stock_items i ON i.id = r.stock_item_id
WHERE i.serial_number IN ('ZY2636A01344','ZY2636A01386','ZY2636A01384','ZY2636A01419','ZY2636A01382');
SELECT l.* FROM sale_order_lines l WHERE l.source_stock_out_line_id IN
  (SELECT id FROM stock_out_lines WHERE stock_out_id = 361);
SELECT id, user_id, entity_name, entity_id, action, old_values, new_values, created_at
FROM audit_logs WHERE (entity_name = 'StockOut' AND entity_id = 361)
   OR (entity_name = 'SaleOrder' AND entity_id = (SELECT sale_order_id FROM stock_out WHERE id = 361))
ORDER BY id;

COMMIT;
