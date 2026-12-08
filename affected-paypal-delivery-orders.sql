-- PayPal delivery orders charged without the delivery fee.
-- Bug live from deploy of commit 3029770 (7 Oct 2026) until the fix is deployed.
-- Run on the PRODUCTION database (read-only query).
--
-- items_total = sum of order items. A correct order has total_amount = items_total + delivery fee.
-- expected_fee: flat rate, or the weight range for the order's weight, else the option's default rate.

SELECT
    o.id,
    o.order_number,
    o.paypal_order_id,
    o.created_at,
    CONCAT(o.customer_first_name, ' ', o.customer_last_name) AS customer,
    o.customer_email,
    o.customer_phone,
    dopt.name                                   AS delivery_option,
    items.items_total,
    o.total_amount                              AS amount_charged,
    o.delivery_fee                              AS fee_recorded,
    COALESCE(
        CASE WHEN dopt.calculated_by = 'flat_rate' THEN dopt.rate END,
        (SELECT r.rate FROM delivery_weight_ranges r
          WHERE r.delivery_option_id = dopt.id
            AND items.total_weight BETWEEN r.min_weight AND r.max_weight
          ORDER BY r.min_weight LIMIT 1),
        dopt.rate
    )                                           AS expected_fee,
    ROUND(items.items_total + COALESCE(
        CASE WHEN dopt.calculated_by = 'flat_rate' THEN dopt.rate END,
        (SELECT r.rate FROM delivery_weight_ranges r
          WHERE r.delivery_option_id = dopt.id
            AND items.total_weight BETWEEN r.min_weight AND r.max_weight
          ORDER BY r.min_weight LIMIT 1),
        dopt.rate, 0
    ) - o.total_amount, 2)                      AS shortfall
FROM orders o
JOIN (
    SELECT oi.order_id,
           SUM(oi.total_price)                     AS items_total,
           SUM(COALESCE(p.weight, 0) * oi.quantity) AS total_weight
    FROM order_items oi
    LEFT JOIN products p ON p.id = oi.product_id
    GROUP BY oi.order_id
) items ON items.order_id = o.id
LEFT JOIN delivery_options dopt ON dopt.id = o.delivery_option_id
WHERE o.payment_method = 'paypal'
  AND o.payment_status = 'paid'
  AND o.delivery_type  = 'delivery'
  AND o.created_at    >= '2026-10-07'
  AND o.total_amount  <= items.items_total + 0.01
ORDER BY o.created_at;

-- Total shortfall: wrap the query above, e.g.
-- SELECT COUNT(*) AS orders, SUM(shortfall) AS total_missed FROM ( <query above> ) t;
