ALTER TABLE `users`
  ADD UNIQUE KEY `uq_users_email_address` (`email_address`);
