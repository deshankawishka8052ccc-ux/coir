<?php
$host = "localhost"; $username = "root"; $password = ""; $dbname = "sehansa_coir";
$conn = new mysqli($host, $username, $password, $dbname);

$message = ""; $msg_class = "";

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $user = trim($_POST['username']);
    $pass = trim($_POST['password']);

    if (!empty($user) && !empty($pass)) {
        
        // 1. දැනට ඩේටාබේස් එකේ ඉන්න මුළු ඇඩ්මින්ලා ගණන චෙක් කරනවා
        $count_stmt = $conn->prepare("SELECT COUNT(id) FROM users");
        $count_stmt->execute();
        $count_stmt->bind_result($admin_count);
        $count_stmt->fetch();
        $count_stmt->close(); // ඊළඟ query එකට කලින් මේක close කරනවා

        // ඇඩ්මින්ලා 2ක් හෝ ඊට වැඩි නම් අලුතෙන් රෙජිස්ටර් වෙන්න දෙන්නේ නැහැ
        if ($admin_count >= 2) {
            $message = "පද්ධතියට ඇතුළත් කළ හැක්කේ පරිපාලකවරුන් (Admins) දෙදෙනෙකු පමණි!"; 
            $msg_class = "text-red-600 bg-red-50";
        } else {
            // Password එක සුරක්ෂිතව Hash කිරීම (Encryption)
            $hashed_password = password_hash($pass, PASSWORD_DEFAULT);

            // Username එක කලින් අරන්ද බලනවා
            $stmt = $conn->prepare("SELECT id FROM users WHERE username = ?");
            $stmt->bind_param("s", $user); $stmt->execute(); $stmt->store_result();

            if ($stmt->num_rows > 0) {
                $message = "මේ Username එක දැනටමත් පද්ධතියේ පවතියි!"; $msg_class = "text-red-600 bg-red-50";
            } else {
                // Userව සාර්ථකව ඇතුළත් කිරීම
                $insert = $conn->prepare("INSERT INTO users (username, password) VALUES (?, ?)");
                $insert->bind_param("ss", $user, $hashed_password);
                if ($insert->execute()) {
                    $message = "ලියාපදිංචිය සාර්ථකයි! දැන් Login විය හැක."; $msg_class = "text-green-600 bg-green-50";
                } else {
                    $message = "යම් දෝෂයක් සිදු විය!"; $msg_class = "text-red-600 bg-red-50";
                }
                $insert->close();
            }
            $stmt->close();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="si">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sehansa Coir - Register</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-[#f9f9f7] flex items-center justify-center min-h-screen p-4">
    <div class="bg-white p-8 rounded-[2rem] shadow-xl border w-full max-w-md">
        <h2 class="text-2xl font-black text-[#5d4037] text-center mb-2 uppercase tracking-wide">SEHANSA COIR</h2>
        <p class="text-xs text-gray-400 font-bold text-center mb-6 uppercase">Admin Registration / ලියාපදිංචි කිරීම</p>
        
        <?php if(!empty($message)): ?>
            <div class="p-4 mb-4 rounded-xl font-bold text-xs text-center <?php echo $msg_class; ?>"><?php echo $message; ?></div>
        <?php endif; ?>

        <form action="register.php" method="POST" class="space-y-4">
            <div>
                <label class="block text-xs font-bold text-gray-500 uppercase mb-1">Username</label>
                <input type="text" name="username" required class="w-full border-2 p-3 rounded-xl focus:ring-2 focus:ring-green-500 outline-none font-semibold text-gray-700">
            </div>
            <div>
                <label class="block text-xs font-bold text-gray-500 uppercase mb-1">Password</label>
                <input type="password" name="password" required class="w-full border-2 p-3 rounded-xl focus:ring-2 focus:ring-green-500 outline-none font-semibold text-gray-700">
            </div>
            <button type="submit" class="w-full bg-[#2e7d32] hover:bg-[#1b5e20] text-white font-black py-4 rounded-xl shadow-md transition uppercase tracking-wider text-xs">Register Admin</button>
        </form>
        <p class="text-center text-xs font-bold text-gray-400 mt-6">දැනටමත් ගිණුමක් පවතියිද? <a href="login.php" class="text-blue-600 hover:underline">මෙහිදී Login වන්න</a></p>
    </div>
</body>
</html>