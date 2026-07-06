<?php
session_start(); // Session එක ආරම්භ කිරීම

$host = "localhost"; $username = "root"; $password = ""; $dbname = "sehansa_coir";
$conn = new mysqli($host, $username, $password, $dbname);

$error = "";

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $user = trim($_POST['username']);
    $pass = trim($_POST['password']);

    if (!empty($user) && !empty($pass)) {
        $stmt = $conn->prepare("SELECT id, password FROM users WHERE username = ?");
        $stmt->bind_param("s", $user); $stmt->execute();
        $result = $stmt->get_result();

        if ($result->num_rows == 1) {
            $row = $result->fetch_assoc();
            // Hash කරපු password එක ගැලපෙනවාදැයි බැලීම
            if (password_verify($pass, $row['password'])) {
                // Session Variables සෙට් කිරීම
                $_SESSION['admin_logged_in'] = true;
                $_SESSION['admin_user'] = $user;
                
                // කෙලින්ම Data Entry Dashboard එකට යැවීම
                header("Location: dataentry.php");
                exit;
            } else {
                $error = "ඇතුළත් කළ මුරපදය (Password) වැරදියි!";
            }
        } else {
            $error = "එවැනි පරිශීලකයෙකු (Username) හමු නොවීය!";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="si">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sehansa Coir - Login</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-[#f9f9f7] flex items-center justify-center min-h-screen p-4">
    <div class="bg-white p-8 rounded-[2rem] shadow-xl border w-full max-w-md">
        <h2 class="text-2xl font-black text-[#5d4037] text-center mb-2 uppercase tracking-wide">SEHANSA COIR</h2>
        <p class="text-xs text-gray-400 font-bold text-center mb-6 uppercase">Admin Secure Login / පද්ධතියට ඇතුළුවීම</p>
        
        <?php if(!empty($error)): ?>
            <div class="p-4 mb-4 rounded-xl bg-red-50 font-bold text-xs text-center text-red-600"><?php echo $error; ?></div>
        <?php endif; ?>

        <form action="login.php" method="POST" class="space-y-4">
            <div>
                <label class="block text-xs font-bold text-gray-500 uppercase mb-1">Username</label>
                <input type="text" name="username" required class="w-full border-2 p-3 rounded-xl focus:ring-2 focus:ring-green-500 outline-none font-semibold text-gray-700">
            </div>
            <div>
                <label class="block text-xs font-bold text-gray-500 uppercase mb-1">Password</label>
                <input type="password" name="password" required class="w-full border-2 p-3 rounded-xl focus:ring-2 focus:ring-green-500 outline-none font-semibold text-gray-700">
            </div>
            <button type="submit" class="w-full bg-[#5d4037] hover:bg-[#4e342e] text-white font-black py-4 rounded-xl shadow-md transition uppercase tracking-wider text-xs">Secure Login</button>
        </form>
        <p class="text-center text-xs font-bold text-gray-400 mt-6">නව ගිණුමක් සෑදීමට <a href="register.php" class="text-green-600 hover:underline">მෙහිදී Register වන්න</a></p>
    </div>
</body>
</html>