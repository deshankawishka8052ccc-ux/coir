<?php
session_start();
// User ලොග් වෙලා නැත්නම් ලොගින් පිටුවට හරවා යැවීම
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header("Location: login.php");
    exit;
}

// --- DATABASE CONNECTION ---
$host = "localhost";
$username = "root"; 
$password = "";     
$dbname = "sehansa_coir";

$conn = new mysqli($host, $username, $password, $dbname);
if ($conn->connect_error) { 
    die("Database Connection Failed: " . $conn->connect_error); 
}

$message = "";
$error = "";

// --- 1. DATA INSERT HANDLING (අමතර ණයක් ඇතුළත් කිරීම) ---
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['add_advance'])) {
    $buyer_id = $conn->real_escape_string($_POST['buyer_id']);
    $amount = floatval($_POST['amount']);
    $description = $conn->real_escape_string($_POST['description']);
    $date_recorded = $conn->real_escape_string($_POST['date_recorded']);
    $type = 'Debt'; // කෙලින්ම ලබාදෙන අමතර ණය නිසා වර්ගය Debt වේ

    if (!empty($buyer_id) && $amount > 0 && !empty($date_recorded)) {
        $stmt = $conn->prepare("INSERT INTO buyer_advances (buyer_id, type, amount, description, date_recorded) VALUES (?, ?, ?, ?, ?)");
        $stmt->bind_param("ssdss", $buyer_id, $type, $amount, $description, $date_recorded);
        
        if ($stmt->execute()) {
            $message = "අමතර ණය මුදල සාර්ථකව පද්ධතියට ඇතුළත් කරන ලදී!";
        } else {
            $error = "දත්ත ඇතුළත් කිරීම අසාර්ථකයි: " . $conn->error;
        }
        $stmt->close();
    } else {
        $error = "කරුණාකර සියලුම අත්‍යවශ්‍ය දත්ත නිවැරදිව පුරවන්න.";
    }
}

// --- 2. DATA DELETE HANDLING (ඇතුළත් කළ ණයක් මකා දැමීම) ---
if (isset($_GET['delete_id'])) {
    $delete_id = intval($_GET['delete_id']);
    $conn->query("DELETE FROM buyer_advances WHERE id = $delete_id");
    header("Location: buyer_advances.php");
    exit();
}

// --- 3. FETCH BUYERS FOR DROPDOWN / SEARCH ---
$buyers_res = $conn->query("SELECT buyer_id, buyer_name FROM buyers ORDER BY buyer_name ASC");
$buyers_list = [];
while($b_row = $buyers_res->fetch_assoc()) {
    $buyers_list[] = $b_row;
}

// --- 4. FILTER HANDLING BY BUYER ---
$selected_buyer = isset($_GET['search_buyer_id']) ? $conn->real_escape_string($_GET['search_buyer_id']) : '';

// Summary Variables
$total_debt = 0;
$total_deduction = 0;
$net_balance = 0;

if (!empty($selected_buyer)) {
    // තෝරාගත් ගැනුම්කරුගේ දත්ත පමණක් ලබාගැනීම
    $sql = "SELECT a.*, b.buyer_name 
            FROM buyer_advances a 
            JOIN buyers b ON a.buyer_id = b.buyer_id 
            WHERE a.buyer_id = '$selected_buyer'
            ORDER BY a.date_recorded DESC";
            
    // සමස්ත එකතුවන් (Summary Calculations)
    $summary_res = $conn->query("SELECT 
                        SUM(CASE WHEN type = 'Debt' THEN amount ELSE 0 END) as total_d,
                        SUM(CASE WHEN type = 'Deduction' THEN amount ELSE 0 END) as total_c
                     FROM buyer_advances WHERE buyer_id = '$selected_buyer'");
    if ($s_row = $summary_res->fetch_assoc()) {
        $total_debt = floatval($s_row['total_d']);
        $total_deduction = floatval($s_row['total_c']);
        $net_balance = $total_debt - $total_deduction;
    }
} else {
    // කිසිවෙකු තෝරා නොමැති නම් සියලුම වාර්තා පෙන්වීම
    $sql = "SELECT a.*, b.buyer_name 
            FROM buyer_advances a 
            JOIN buyers b ON a.buyer_id = b.buyer_id 
            ORDER BY a.date_recorded DESC";
}

$result = $conn->query($sql);
$advances_list = [];
while ($row = $result->fetch_assoc()) {
    $advances_list[] = $row;
}
?>

<!DOCTYPE html>
<html lang="si">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sehansa Coir - Buyer Extra Naya (Advance)</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://unpkg.com/lucide@latest"></script>
    <style>
        :root { --primary-brown: #5d4037; }
        body { font-family: 'Segoe UI', sans-serif; background-color: #f9f9f7; }
        .sidebar-expanded { width: 260px !important; }
        .nav-text { white-space: nowrap; opacity: 0; transition: opacity 0.2s; pointer-events: none; }
        .sidebar-expanded .nav-text { opacity: 1; pointer-events: auto; }
        .grid-table { border-collapse: collapse; width: 100%; background: white; }
        .grid-table th, .grid-table td { border: 1px solid #e5e7eb; padding: 14px 16px; text-align: left; }
        .grid-table th { background-color: #fdfdfb; color: var(--primary-brown); font-size: 11px; font-weight: 800; text-transform: uppercase; }
        .grid-table tr:hover { background-color: #f9f9f1; }
    </style>
</head>
<body class="flex min-h-screen">

    <!-- Sidebar Navigation -->
    <aside id="sidebar" class="h-screen bg-[#5d4037] text-white w-20 fixed left-0 top-0 flex flex-col shadow-2xl transition-all duration-300 z-50 overflow-hidden">
        <div class="p-6 cursor-pointer flex items-center" onclick="toggleSidebar()">
            <i data-lucide="menu" class="w-8 h-8 text-green-400"></i>
            <span class="nav-text ml-4 font-black text-green-400 text-xl">SEHANSA</span>
        </div>
        <nav class="flex-1 px-3 mt-6 space-y-4 flex flex-col h-[calc(100vh-100px)]">
            <a href="dataentry.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition">
                <i data-lucide="layout-dashboard"></i>
                <span class="nav-text ml-4">Data Entry Form</span>
            </a>
            <a href="suppliers.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition">
               <i data-lucide="users"></i>
               <span class="nav-text ml-4">Supplier Advance</span>
            </a>
            <a href="reports.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition">
                <i data-lucide="file-spreadsheet"></i>
                <span class="nav-text ml-4">Reports & Records</span>
            </a>
            <div class="flex items-center p-3 bg-[#2e7d32] rounded-2xl cursor-pointer">
                <i data-lucide="hand-coins"></i>
                <span class="nav-text ml-4 font-bold">Buyer Extra Naya</span>
            </div>
            <a href="buyer_details.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition">
                <i data-lucide="building-2"></i>
                <span class="nav-text ml-4">Buyer Details</span>
            </a>
            
            <a href="logout.php" onclick="confirmLogout(event)" class="flex items-center p-3 hover:bg-red-700/80 rounded-2xl cursor-pointer transition text-red-200 hover:text-white mt-auto mb-4">
               <i data-lucide="log-out"></i>
               <span class="nav-text ml-4 font-bold">Log Out</span>
            </a>
        </nav>
    </aside>

    <!-- Main Content Area -->
    <main id="main-content" class="flex-1 ml-20 transition-all duration-300">
        <header class="bg-white border-b p-6 shadow-sm">
            <h1 class="text-xl font-black text-[#5d4037] tracking-wide uppercase">Buyer Extra Naya / ගැනුම්කරුවන්ගේ අමතර ණය කළමනාකරණය</h1>
        </header>

        <div class="p-6 md:p-10 max-w-6xl mx-auto space-y-8">
            
            <!-- Alert Messages -->
            <?php if(!empty($message)): ?>
                <div class="p-4 bg-green-100 border-l-4 border-green-500 text-green-800 rounded-xl font-bold text-sm"><?php echo $message; ?></div>
            <?php endif; ?>
            <?php if(!empty($error)): ?>
                <div class="p-4 bg-red-100 border-l-4 border-red-500 text-red-800 rounded-xl font-bold text-sm"><?php echo $error; ?></div>
            <?php endif; ?>

            <!-- SEARCH / FILTER SECTION -->
            <div class="bg-white p-6 shadow-md rounded-[2rem] border">
                <form method="GET" action="" class="flex flex-col md:flex-row items-end gap-4">
                    <div class="flex-1 w-full">
                        <label class="block text-xs font-bold text-gray-500 uppercase mb-2">ගැනුම්කරු අනුව විස්තර සෙවීම (Search by Buyer)</label>
                        <select name="search_buyer_id" class="w-full border-2 p-3 rounded-xl uppercase font-semibold bg-white outline-none focus:border-green-500">
                            <option value="">-- සියලුම ගැනුම්කරුවන්ගේ විස්තර පෙන්වන්න --</option>
                            <?php foreach($buyers_list as $b): ?>
                                <option value="<?php echo $b['buyer_id']; ?>" <?php echo $selected_buyer == $b['buyer_id'] ? 'selected' : ''; ?>>
                                    <?php echo strtoupper($b['buyer_name']); ?> (<?php echo $b['buyer_id']; ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="flex gap-2 w-full md:w-auto">
                        <button type="submit" class="flex-1 md:flex-none bg-[#5d4037] hover:bg-[#4e342e] text-white font-bold px-6 py-3.5 rounded-xl transition flex items-center justify-center gap-2">
                            <i data-lucide="search" class="w-4 h-4"></i> Search
                        </button>
                        <?php if(!empty($selected_buyer)): ?>
                            <a href="buyer_advances.php" class="bg-gray-200 hover:bg-gray-300 text-gray-700 font-bold px-6 py-3.5 rounded-xl transition flex items-center justify-center">
                                Clear
                            </a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>

            <!-- BUYER FINANCIAL SUMMARY (පෙන්වන්නේ සෙවීමක් කර ඇති විට පමණි) -->
            <?php if(!empty($selected_buyer)): ?>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
                <div class="bg-white p-6 rounded-[2rem] border shadow-sm border-l-4 border-l-red-500">
                    <p class="text-xs font-bold text-gray-400 uppercase">මුළු ලබාගත් ණය (Total Extra Debt)</p>
                    <p class="text-2xl font-black text-red-600 mt-1">Rs. <?php echo number_format($total_debt, 2); ?></p>
                </div>
                <div class="bg-white p-6 rounded-[2rem] border shadow-sm border-l-4 border-l-purple-500">
                    <p class="text-xs font-bold text-gray-400 uppercase">බිල්පත් වලින් කැපූ මුළු මුදල (Total Deductions)</p>
                    <p class="text-2xl font-black text-purple-600 mt-1">Rs. <?php echo number_format($total_deduction, 2); ?></p>
                </div>
                <div class="bg-white p-6 rounded-[2rem] border shadow-sm border-l-4 border-l-green-600 <?php echo $net_balance > 0 ? 'bg-amber-50/50' : 'bg-green-50/50'; ?>">
                    <p class="text-xs font-bold text-gray-400 uppercase">තවමත් ගෙවීමට ඇති ඉතිරි ණය (Net Due Balance)</p>
                    <p class="text-2xl font-black <?php echo $net_balance > 0 ? 'text-amber-700' : 'text-green-700'; ?> mt-1">
                        Rs. <?php echo number_format($net_balance, 2); ?>
                    </p>
                </div>
            </div>
            <?php endif; ?>

            <!-- Input Form Card -->
            <div class="bg-white shadow-md rounded-[2rem] border overflow-hidden">
                <div class="bg-[#5d4037] p-4 text-white font-bold flex items-center gap-2">
                    <i data-lucide="plus-circle" class="text-green-400"></i> අලුතින් අමතර ණයක් එකතු කිරීම (Add Extra Naya)
                </div>
                <form method="POST" action="" class="p-6 grid grid-cols-1 md:grid-cols-2 gap-6">
                    <div>
                        <label class="block text-xs font-bold text-gray-500 uppercase mb-2">Business / Buyer Name</label>
                        <select name="buyer_id" required class="w-full border-2 p-3 rounded-xl uppercase font-semibold bg-white outline-none focus:border-green-500">
                            <option value="">-- බායර් කෙනෙක් තෝරන්න --</option>
                            <?php foreach($buyers_list as $b): ?>
                                <option value="<?php echo $b['buyer_id']; ?>" <?php echo $selected_buyer == $b['buyer_id'] ? 'selected' : ''; ?>>
                                    <?php echo strtoupper($b['buyer_name']); ?> (<?php echo $b['buyer_id']; ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-gray-500 uppercase mb-2">ණය මුදල (Advance / Debt Amount)</label>
                        <input type="number" step="0.01" name="amount" placeholder="Rs. 0.00" required class="w-full border-2 p-3 rounded-xl font-bold outline-none focus:border-green-500">
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-gray-500 uppercase mb-2">ලබාදුන් දිනය (Date Given)</label>
                        <input type="date" name="date_recorded" value="<?php echo date('Y-m-d'); ?>" required class="w-full border-2 p-3 rounded-xl font-bold outline-none focus:border-green-500">
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-gray-500 uppercase mb-2">විස්තරය (Description / Reason)</label>
                        <input type="text" name="description" placeholder="උදා: චෙක්පත් මාරු කිරීම හෝ අත්තිකාරම් මුදල්" class="w-full border-2 p-3 rounded-xl outline-none focus:border-green-500">
                    </div>

                    <div class="md:col-span-2 pt-2">
                        <button type="submit" name="add_advance" class="w-full bg-[#2e7d32] hover:bg-[#1b5e20] text-white font-black py-4 rounded-xl transition uppercase tracking-wide shadow-md">
                            Save Advance Record / ණය දත්තය සුරකින්න
                        </button>
                    </div>
                </form>
            </div>

            <!-- History Table Card -->
            <div class="space-y-4">
                <h2 class="text-base font-black text-[#5d4037] flex items-center gap-2">
                    <i data-lucide="history" class="text-green-600"></i> 
                    <?php echo !empty($selected_buyer) ? "තෝරාගත් ගැනුම්කරුගේ ලබාදුන් අමතර ණය සහ බිල්පත් වලින් කැපීම් ඉතිහාසය" : "සියලුම ලබාදුන් අමතර ණය සහ බිල්පත් වලින් කැපීම් ඉතිහාසය"; ?>
                </h2>
                <div class="bg-white rounded-[2rem] shadow-sm border overflow-hidden">
                    <div class="overflow-x-auto">
                        <table class="grid-table">
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Buyer Name</th>
                                    <th>Type</th>
                                    <th class="text-right">Amount</th>
                                    <th>Description / Bill Info</th>
                                    <th class="text-center">Action</th>
                                </tr>
                            </thead>
                            <tbody class="text-sm font-medium">
                                <?php if(count($advances_list) === 0): ?>
                                    <tr>
                                        <td colspan="6" class="p-8 text-center text-gray-400 font-bold">කිසිදු අමතර ණය දත්තයක් සොයාගත නොහැක.</td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach($advances_list as $adv): ?>
                                        <tr>
                                            <td class="text-xs font-bold text-gray-500"><?php echo $adv['date_recorded']; ?></td>
                                            <td class="font-black text-xs">[<?php echo $adv['buyer_id']; ?>] <?php echo strtoupper($adv['buyer_name']); ?></td>
                                            <td>
                                                <?php if($adv['type'] == 'Debt'): ?>
                                                    <span class="px-3 py-1 text-[10px] font-black bg-red-100 text-red-800 border border-red-200 rounded-full">EXTRA DEBT (ණය)</span>
                                                <?php else: ?>
                                                    <span class="px-3 py-1 text-[10px] font-black bg-purple-100 text-purple-800 border border-purple-200 rounded-full">DEDUCTION (කැපීම)</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-right font-black <?php echo $adv['type'] == 'Debt' ? 'text-red-600' : 'text-purple-600'; ?>">
                                                Rs. <?php echo number_format($adv['amount'], 2); ?>
                                            </td>
                                            <td class="text-xs text-gray-600 font-semibold"><?php echo !empty($adv['description']) ? $adv['description'] : '-'; ?></td>
                                            <td class="text-center">
                                                <!-- බිලෙන් ස්වයංක්‍රීයව කැපෙන ඒවා මැකීමට ඉඩ නොදේ (transaction_id නැති ඒවා පමණක් මැකිය හැක) -->
                                                <?php if(empty($adv['transaction_id'])): ?>
                                                    <a href="buyer_advances.php?delete_id=<?php echo $adv['id']; ?>" onclick="return confirm('මෙම ණය වාර්තාව සදහටම මකා දැමීමට ඔබට විශ්වාසද?')" class="text-red-500 hover:text-red-700 transition">
                                                        <i data-lucide="trash-2" class="w-5 h-5 mx-auto"></i>
                                                    </a>
                                                <?php else: ?>
                                                    <span class="text-gray-300 text-xs italic font-bold">Bill Action</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

        </div>
    </main>

    <script>
        // Lucide Icons සක්‍රීය කිරීම
        lucide.createIcons();

        // Sidebar එක expand/collapse කරන ශ්‍රිතය
        function toggleSidebar() {
            const sb = document.getElementById('sidebar');
            const mc = document.getElementById('main-content');
            sb.classList.toggle('sidebar-expanded');
            mc.style.marginLeft = sb.classList.contains('sidebar-expanded') ? "260px" : "80px";
        }

        // Logout වීමේදී අසන Confirm Message එක
        function confirmLogout(event) {
            event.preventDefault(); 
            if (confirm("ඔබට විශ්වාසද පද්ධතියෙන් ඉවත් වීමට අවශ්‍ය බව?")) {
                window.location.href = "logout.php";
            }
        }
    </script>
</body>
</html>
<?php $conn->close(); ?>