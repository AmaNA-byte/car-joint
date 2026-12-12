-- Car Joint is the only seller. Every other account is a buyer.
-- 1) Old seller / buyer-and-seller accounts become buyers
UPDATE `users` SET `role` = 'buyer' WHERE `role` IN ('seller', 'buyer_seller');

-- 2) Only "buyer" and "admin" are allowed from now on
ALTER TABLE `users` MODIFY `role` ENUM('buyer', 'admin') NOT NULL DEFAULT 'buyer';

-- 3) All cars (and past order lines) belong to Car Joint, represented by the first admin account
SET @carjoint := (SELECT MIN(user_id) FROM `users` WHERE `role` = 'admin');
UPDATE `cars` SET `seller_id` = @carjoint WHERE `seller_id` <> @carjoint;
UPDATE `order_items` SET `seller_id` = @carjoint WHERE `seller_id` <> @carjoint;
