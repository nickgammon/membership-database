-- An index on the address, so the per-address failure counter in
-- Auth::addressLockedOut() is one indexed count rather than a scan of the
-- whole event log.  It runs on every login attempt, which is exactly the
-- request an attacker is trying to make cheap for themselves.
--
-- Re-running install_schema.php re-applies this; error 1061 (duplicate key)
-- is one of the ones it swallows and reports.

ALTER TABLE `{PREFIX}audit`
  ADD KEY `ix_audit_ip_date` (`Remote_IP`, `Audit_Date`);
