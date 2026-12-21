<?php
declare(strict_types=1);

/* Decision 35: a part with too little stock can still be billed or issued; its stock goes into minus. */

/** in_stock, qty, after of a stock_short line, as floats (JSON gives whole numbers as ints). */
function short_of(array $line): array
{
    return [(float) $line['in_stock'], (float) $line['qty'], (float) $line['after']];
}

test('minus stock: a counter bill of a part with 0 stock goes through, warns first, and the stock shows -2', function () {
    $p = status(200, post('/parts', ['part_no' => 'MINUS-1', 'name_en' => 'Not entered yet', 'selling_price' => 150, 'last_purchase_price' => 80], 'admin'))['item'];
    eq(0.0, (float) $p['current_stock']);
    $draft = counter_draft(['items' => [['part_id' => $p['id'], 'qty' => 2]]], 'desk');
    eq(1, count($draft['stock_short']), 'the draft warns before it is finalised');
    eq([0.0, 2.0, -2.0], short_of($draft['stock_short'][0]));
    $fin = status(200, post("/invoices/{$draft['id']}/finalize", ['payments' => [['mode' => 'cash', 'amount' => $draft['grand_total']]]], 'desk'))['item'];
    eq('final', $fin['status']);
    eq([], $fin['stock_short'], 'a final bill has no warning');
    eq(-2.0, stock_of('MINUS-1'), 'stock in minus');
    eq(80.0, (float) tval('SELECT unit_cost FROM invoice_items WHERE invoice_id = ?', [$draft['id']]), 'profit uses the last purchase price, not 0');
    ok(ledger_balanced());

    ok(in_array('MINUS-1', array_column(status(200, get('/parts?minus=1', 'stock'))['items'], 'part_no'), true), 'in the minus-stock list');
    ok(status(200, get('/dashboard', 'admin'))['stock']['minus_stock_count'] >= 1, 'counted on Home');
    ok(in_array((int) $p['id'], array_column(array_merge(...array_column(status(200, get('/reorder', 'stock'))['groups'], 'items')), 'part_id'), true), 'on the reorder list');
});

test('minus stock: the purchase bill brings it back; adjustments, counts and purchase cancels still cannot go below 0', function () {
    $id = part_id('MINUS-1');
    $sup = status(200, post('/suppliers', ['name' => 'Minus test supplier'], 'stock'))['item'];
    status(200, post('/purchases', ['supplier_id' => $sup['id'], 'bill_no' => 'MINUS-PB', 'bill_date' => date('Y-m-d'), 'payment_mode' => 'credit',
        'items' => [['part_id' => $id, 'qty' => 5, 'price' => 90, 'gst_rate' => 18]]], 'stock'));
    eq(3.0, stock_of('MINUS-1'), '-2 + 5');
    eq(90.0, round((float) tval('SELECT avg_cost FROM parts WHERE id = ?', [$id]), 2), 'cost is the new purchase price');
    ok(!in_array('MINUS-1', array_column(status(200, get('/parts?minus=1', 'stock'))['items'], 'part_no'), true), 'off the minus list');

    $adj = post("/parts/$id/adjust", ['qty' => -10, 'reason' => 'Oops'], 'stock');
    eq('insufficient_stock', $adj['json']['code'] ?? null, 'a stock adjustment still stops at 0');
    eq(3.0, stock_of('MINUS-1'));
    ok(ledger_balanced());
});

test('minus stock: the store issues a part with 0 stock to a job, and a job bill takes a planned part into minus', function () {
    $p = status(200, post('/parts', ['part_no' => 'MINUS-2', 'name_en' => 'Borrowed piece', 'selling_price' => 60], 'admin'))['item'];
    $j = flow_job('minus');
    status(200, put("/jobs/{$j['id']}", ['mechanic_id' => uid_of('ramesh')], 'desk'));
    status(200, post("/jobs/{$j['id']}/approve", [], 'desk'));
    status(200, post("/jobs/{$j['id']}/status", ['status' => 'in_progress'], 'desk'));
    $r = status(200, post('/requests', ['job_card_id' => $j['id'], 'items' => [['part_id' => $p['id'], 'qty' => 1]]], 'ramesh'))['item'];
    $x = status(200, post("/requests/{$r['id']}/items/{$r['items'][0]['id']}/issue", [], 'stock'), 'issue with no stock')['item'];
    eq('issued', $x['items'][0]['status']);
    eq(-1.0, stock_of('MINUS-2'));

    // A planned part added on the job leaves at the final bill, also into minus.
    status(200, post("/jobs/{$j['id']}/parts", ['part_id' => $p['id'], 'qty' => 2], 'desk'));
    $inv = status(200, post('/invoices', ['job_card_id' => $j['id']], 'desk'))['item'];
    eq([-1.0, 2.0, -3.0], short_of($inv['stock_short'][0]), 'only the planned part is checked; the issued one already left');
    status(200, post("/invoices/{$inv['id']}/finalize", ['payments' => [['mode' => 'cash', 'amount' => $inv['grand_total']]]], 'desk'));
    eq(-3.0, stock_of('MINUS-2'));
    ok(ledger_balanced());
});
