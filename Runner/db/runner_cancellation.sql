-- Runner self-cancellation + GCash refund (the app also adds these columns automatically if they are missing).
ALTER TABLE registration
  ADD COLUMN cancelled_at  DATETIME DEFAULT NULL,
  ADD COLUMN refund_status VARCHAR(20) DEFAULT NULL,
  ADD COLUMN refund_ref    VARCHAR(60) DEFAULT NULL,
  ADD COLUMN refund_amount DECIMAL(9,2) DEFAULT NULL,
  ADD COLUMN refunded_at   DATETIME DEFAULT NULL;
