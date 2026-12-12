-- Customers can pay cash at handover instead of paying online with Paystack.
-- Cash orders start as 'pending' (car reserved, cash due at handover) and become 'paid' when the admin confirms the cash.
ALTER TABLE orders ADD COLUMN payment_method ENUM('paystack','cash') NOT NULL DEFAULT 'paystack' AFTER order_status;
