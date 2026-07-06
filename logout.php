<?php
session_start();

// 1. Session එකේ තියෙන ඔක්කොම දත්ත මකා දැමීම
$_SESSION = array();

// 2. Session Cookie එක බ්‍රවුසර් එකෙන් අයින් කිරීම
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params["path"], $params["domain"],
        $params["secure"], $params["httponly"]
    );
}

// 3. සර්වර් එකේ තියෙන Session එක සම්පූර්ණයෙන්ම විනාශ කිරීම
session_destroy();

// 4. කෙලින්ම යූසර්ව login.php පිටුවට හරවා යැවීම
header("Location: login.php");
exit;
?>