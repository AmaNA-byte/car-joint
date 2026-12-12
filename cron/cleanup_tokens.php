<?php

require_once __DIR__ . '/../config/database.php';

$database = new Database();
$db = $database->getConnection();

// Delete expired email verification tokens
$query = "DELETE FROM email_verifications WHERE expires_at < NOW()";
$stmt = $db->prepare($query);
$stmt->execute();
$deleted_verifications = $stmt->rowCount();

// Delete expired password reset tokens
$query = "DELETE FROM password_resets WHERE expires_at < NOW()";
$stmt = $db->prepare($query);
$stmt->execute();
$deleted_resets = $stmt->rowCount();

// Delete login / email-request attempts older than a day (no longer counted)
$query = "DELETE FROM auth_attempts WHERE attempted_at < NOW() - INTERVAL 1 DAY";
$stmt = $db->prepare($query);
try {
    $stmt->execute();
    $deleted_attempts = $stmt->rowCount();
} catch (PDOException $e) {
    $deleted_attempts = 0; // table not created yet
}

echo "Cleanup completed:\n";
echo "- Deleted {$deleted_verifications} expired verification tokens\n";
echo "- Deleted {$deleted_resets} expired password reset tokens\n";
echo "- Deleted {$deleted_attempts} old login attempts\n";
?>