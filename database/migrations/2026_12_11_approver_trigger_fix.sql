-- Only check the approver's role when the approver is being set or changed.
-- Before: every UPDATE of a car (selling it, editing it) failed once the admin
-- who approved it was no longer an admin.
DROP TRIGGER IF EXISTS check_car_approver_role;
DELIMITER //
CREATE TRIGGER check_car_approver_role BEFORE UPDATE ON cars FOR EACH ROW
BEGIN
    DECLARE user_role VARCHAR(20);
    IF NEW.approved_by IS NOT NULL AND (OLD.approved_by IS NULL OR NEW.approved_by <> OLD.approved_by) THEN
        SELECT `role` INTO user_role FROM users WHERE user_id = NEW.approved_by;
        IF user_role IS NULL OR user_role != 'admin' THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Only admins can approve car listings';
        END IF;
    END IF;
END//
DELIMITER ;

DROP TRIGGER IF EXISTS check_spare_part_approver_role;
DELIMITER //
CREATE TRIGGER check_spare_part_approver_role BEFORE UPDATE ON spare_parts FOR EACH ROW
BEGIN
    DECLARE user_role VARCHAR(20);
    IF NEW.approved_by IS NOT NULL AND (OLD.approved_by IS NULL OR NEW.approved_by <> OLD.approved_by) THEN
        SELECT `role` INTO user_role FROM users WHERE user_id = NEW.approved_by;
        IF user_role IS NULL OR user_role != 'admin' THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Only admins can approve spare part listings';
        END IF;
    END IF;
END//
DELIMITER ;
