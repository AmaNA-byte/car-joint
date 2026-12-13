<?php
// Manual PHPMailer includes (NO COMPOSER NEEDED)
require_once __DIR__ . '/vendor/PHPMailer/Exception.php';
require_once __DIR__ . '/vendor/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/vendor/PHPMailer/SMTP.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

// Load email config
require_once __DIR__ . '/../config/email.php';

// Helper functions
function clean($data) {
    return htmlspecialchars(trim(stripslashes($data)));
}

function isValidEmail($email) {
    return filter_var($email, FILTER_VALIDATE_EMAIL);
}

function generateVerificationCode() {
    return str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT); // random_int is unpredictable; rand() is not
}

function generateToken($length = 32) {
    return bin2hex(random_bytes($length));
}

function sendEmail($to, $subject, $message) {
    // Render's free plan blocks outgoing SMTP, so on the live site email goes through
    // Brevo's web API (plain HTTPS) whenever BREVO_API_KEY is set in .env.
    if (env('BREVO_API_KEY', '') !== '') {
        return sendEmailViaBrevo($to, $subject, $message);
    }

    $mail = new PHPMailer(true);
    
    try {
        // Server settings
        $mail->isSMTP();
        $mail->Host       = MAIL_HOST;
        $mail->SMTPAuth   = true;
        $mail->Username   = MAIL_USERNAME;
        $mail->Password   = MAIL_PASSWORD;
        $mail->SMTPSecure = MAIL_ENCRYPTION;
        $mail->Port       = MAIL_PORT;
        
        // XAMPP on a laptop often has no certificate bundle, so certificate checks are
        // skipped on localhost only. On a real server they always stay on.
        if (in_array($_SERVER['SERVER_NAME'] ?? 'localhost', ['localhost', '127.0.0.1', '::1'], true)) {
            $mail->SMTPOptions = ['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]];
        }
        
        // Recipients
        $mail->setFrom(MAIL_FROM_ADDRESS, MAIL_FROM_NAME);
        $mail->addAddress($to);
        $mail->addReplyTo(MAIL_USERNAME, 'Car Joint Support');
        
        // Content
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $message;
        $mail->AltBody = strip_tags($message);
        
        $mail->send();
        return true;
        
    } catch (Exception $e) {
        error_log("Email Error: {$mail->ErrorInfo}");
        return false;
    }
}

function sendEmailViaBrevo($to, $subject, $message) {
    $payload = [
        'sender'      => ['name' => MAIL_FROM_NAME, 'email' => MAIL_FROM_ADDRESS],
        'to'          => [['email' => $to]],
        'replyTo'     => ['email' => MAIL_USERNAME !== '' ? MAIL_USERNAME : MAIL_FROM_ADDRESS, 'name' => 'Car Joint Support'],
        'subject'     => $subject,
        'htmlContent' => $message,
        'textContent' => strip_tags($message),
    ];

    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_HTTPHEADER     => [
            'accept: application/json',
            'content-type: application/json',
            'api-key: ' . env('BREVO_API_KEY'),
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
    ]);
    $response = curl_exec($ch);
    $status   = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error    = curl_error($ch);
    curl_close($ch);

    if ($status >= 200 && $status < 300) {
        return true;
    }
    // Brevo's error body says why (e.g. unverified sender) but never contains the API key
    error_log('Email Error (Brevo): HTTP ' . $status . ' ' . ($error !== '' ? $error : substr((string)$response, 0, 300)));
    return false;
}

function getVerificationEmailTemplate($name, $code) {
    return "
    <!DOCTYPE html>
    <html>
    <head>
        <style>
            body { 
                font-family: Arial, sans-serif; 
                line-height: 1.6; 
                color: #333; 
                margin: 0; 
                padding: 0; 
                background-color: #f4f4f4; 
            }
            .container { 
                max-width: 600px; 
                margin: 30px auto; 
                background: white; 
                border-radius: 10px; 
                overflow: hidden; 
                box-shadow: 0 2px 10px rgba(0,0,0,0.1); 
            }
            .header { 
                background: linear-gradient(135deg, #E0101E 0%, #B50D18 100%); 
                color: white; 
                padding: 30px; 
                text-align: center; 
            }
            .header h1 { margin: 0; font-size: 28px; }
            .content { padding: 40px 30px; }
            .code-box { 
                background: #f8f9fa; 
                border: 2px dashed #E0101E; 
                border-radius: 10px; 
                padding: 30px; 
                text-align: center; 
                margin: 30px 0; 
            }
            .code { 
                font-size: 48px; 
                font-weight: bold; 
                color: #E0101E; 
                letter-spacing: 10px; 
                font-family: 'Courier New', monospace; 
            }
            .footer { 
                background: #f8f8f8; 
                padding: 20px; 
                text-align: center; 
                font-size: 12px; 
                color: #666; 
            }
            .warning { 
                background: #fff3cd; 
                border-left: 4px solid #ffc107; 
                padding: 15px; 
                margin: 20px 0; 
                font-size: 14px; 
            }
        </style>
    </head>
    <body>
        <div class='container'>
            <div class='header'>
                <h1>🚗 Welcome to Car Joint!</h1>
            </div>
            <div class='content'>
                <h2>Hi {$name},</h2>
                <p>Thank you for registering with Car Joint! To verify your email address, please enter this verification code:</p>
                
                <div class='code-box'>
                    <div class='code'>{$code}</div>
                    <p style='margin-top: 15px; color: #666; font-size: 14px;'>Enter this code on the verification page</p>
                </div>
                
                <div class='warning'>
                    <strong>⏰ Important:</strong> This code will expire in 24 hours.
                </div>
                
                <p style='font-size: 14px; color: #666;'>If you didn't create an account with Car Joint, please ignore this email.</p>
            </div>
            <div class='footer'>
                <p>© " . date('Y') . " Car Joint. All rights reserved.</p>
                <p>This is an automated message, please do not reply.</p>
            </div>
        </div>
    </body>
    </html>
    ";
}

function getPasswordResetEmailTemplate($name, $code) {
    return "
    <!DOCTYPE html>
    <html>
    <head>
        <style>
            body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; margin: 0; padding: 0; background-color: #f4f4f4; }
            .container { max-width: 600px; margin: 30px auto; background: white; border-radius: 10px; overflow: hidden; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
            .header { background: linear-gradient(135deg, #E0101E 0%, #B50D18 100%); color: white; padding: 30px; text-align: center; }
            .content { padding: 40px 30px; }
            .code-box { background: #f8f9fa; border: 2px dashed #E0101E; border-radius: 10px; padding: 30px; text-align: center; margin: 30px 0; }
            .code { font-size: 48px; font-weight: bold; color: #E0101E; letter-spacing: 10px; font-family: 'Courier New', monospace; }
            .footer { background: #f8f8f8; padding: 20px; text-align: center; font-size: 12px; color: #666; }
            .warning { background: #ffebee; border-left: 4px solid #f44336; padding: 15px; margin: 20px 0; font-size: 14px; }
        </style>
    </head>
    <body>
        <div class='container'>
            <div class='header'>
                <h1>🔐 Password Reset</h1>
            </div>
            <div class='content'>
                <h2>Hi {$name},</h2>
                <p>We received a request to reset your password. Use this code to complete the process:</p>
                
                <div class='code-box'>
                    <div class='code'>{$code}</div>
                    <p style='margin-top: 15px; color: #666; font-size: 14px;'>Enter this code on the password reset page</p>
                </div>
                
                <div class='warning'>
                    <strong>⚠️ Security Alert:</strong><br>
                    This code expires in 1 hour.<br>
                    If you didn't request this, please ignore this email.
                </div>
            </div>
            <div class='footer'>
                <p>© " . date('Y') . " Car Joint. All rights reserved.</p>
            </div>
        </div>
    </body>
    </html>
    ";
}

/**
 * Password rules used by register, reset-password and the profile page.
 * Returns a list of problems (empty = password is fine).
 */
function passwordPolicyErrors($password, $email = '') {
    $errors = [];
    if (strlen($password) < 8) {
        $errors[] = "Password must be at least 8 characters.";
    }
    if (strlen($password) > 72) {
        $errors[] = "Password must be 72 characters or fewer.";   // bcrypt ignores anything longer
    }
    $lower = strtolower($password);
    $common = [
        'password', 'password1', 'password12', 'password123', 'password1234', 'passw0rd', 'p@ssword', 'p@ssw0rd',
        '12345678', '123456789', '1234567890', '0123456789', '987654321', '87654321', '11111111', '00000000',
        '12341234', '11223344', '12121212', '123123123', '1q2w3e4r', '1qaz2wsx', 'zaq12wsx', 'qwertyui',
        'qwerty12', 'qwerty123', 'qwerty1234', 'qwertyuiop', 'asdfghjk', 'asdfasdf', 'zxcvbnm1', 'abcd1234',
        'abc12345', 'abcdefgh', 'aa123456', 'iloveyou', 'iloveyou1', 'sunshine', 'princess', 'football',
        'baseball', 'superman', 'whatever', 'trustno1', 'starwars', 'dragon123', 'master123', 'monkey123',
        'letmein1', 'welcome1', 'welcome123', 'computer', 'internet', 'michelle', 'jennifer', 'charlie1',
        'shadow123', 'admin123', 'admin1234', 'administrator', 'changeme', 'default1', 'secret123',
        'freedom1', 'blessing', 'blessed1', 'godisgood', 'jesus123', 'jesuschrist', 'ghana123', 'accra123',
        'carjoint', 'carjoint1', 'carjoint123', 'carhub123', 'mercedes', 'toyota123',
    ];
    if (in_array($lower, $common, true) || preg_match('/^(.)\1+$/', $password)) {
        $errors[] = "That password is too common or easy to guess. Please choose another.";
    }
    if ($email !== '' && $lower === strtolower(trim($email))) {
        $errors[] = "Password can't be the same as your email address.";
    }
    return $errors;
}
?>
