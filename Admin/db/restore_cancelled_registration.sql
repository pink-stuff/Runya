-- Gives the runner their registration back after the Admin cancelled it by mistake.
-- Import once in phpMyAdmin (select the runya database first).
-- It only touches this one record (GCash ref sim_pay_7f25e6168293) and only while it is still 'cancelled'.
-- The bib number stays reserved for the runner (bibs are unique per event), so it is safe to restore.
UPDATE registration
SET status = 'confirmed', paid_at = COALESCE(paid_at, NOW()), reserved_until = NULL
WHERE user_id=2 AND payment_ref = 'sim_pay_7f25e6168293' AND status = 'cancelled';
