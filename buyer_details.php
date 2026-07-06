<?php
session_start();
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header("Location: login.php"); exit;
}

$host = "localhost"; $username = "root"; $password = ""; $dbname = "sehansa_coir";
$conn = new mysqli($host, $username, $password, $dbname);
if ($conn->connect_error) { die("Database Connection Failed: " . $conn->connect_error); }

$selected_buyer = "";
if (isset($_POST['buyer_id'])) { $selected_buyer = $_POST['buyer_id']; }
elseif (isset($_GET['buyer_id'])) { $selected_buyer = $_GET['buyer_id']; }

// --- FETCH ALL BUYERS FOR DROPDOWN ---
$buyers_res = $conn->query("SELECT buyer_id, buyer_name FROM buyers ORDER BY buyer_name ASC");
$buyers_list = [];
while($b_row = $buyers_res->fetch_assoc()) { $buyers_list[] = $b_row; }

$total_loads = 0; $total_value = 0; $total_received = 0;
$total_load_due = 0; $total_extra_naya_remaining = 0; $grand_total_due = 0;
$merged_history = [];

if (!empty($selected_buyer)) {
    
    // 1. FETCH TRANSACTIONS (LOADS) - Exact Matching Columns According to phpMyAdmin
    $stmt = $conn->prepare("SELECT * FROM transactions WHERE buyer_id = ? ORDER BY received_date ASC");
    $stmt->bind_param("s", $selected_buyer); $stmt->execute(); $trans_res = $stmt->get_result();
    
    while ($t_row = $trans_res->fetch_assoc()) {
        $total_loads++;
        
        // phpMyAdmin එකේ තියෙන සැබෑ Column Names ගැලපීම
        $load_val = floatval($t_row['load_price']); 
        $l_due = floatval($t_row['due_money']);
        
        // ලැබුණු මුදල = මුළු මුදල - හිඟ මුදල
        $t_received = $load_val - $l_due; 
        
        $total_value += $load_val;
        $total_received += $t_received;
        
        // Status එක 'Paid' නොවේ නම් පමණක් හිඟ මුදල එකතු වේ
        if (strcasecmp($t_row['status'], 'paid') !== 0) {
            $total_load_due += $l_due;
        }

        // ලස්සන Description එකක් සෑදීම (Kilo එකක් ඇත්නම් එයද පෙන්වයි)
        $desc = "Load Record";
        if (floatval($t_row['kilo']) > 0) {
            $desc .= " (KG: " . number_format($t_row['kilo']) . " @ Rs." . number_format($t_row['price'], 2) . ")";
        }

        $merged_history[] = [
            'timestamp' => strtotime($t_row['received_date'] . ' 00:00:00'),
            'date' => $t_row['received_date'],
            'ref' => !empty($t_row['invoice_number']) ? $t_row['invoice_number'] : "INV-".$t_row['id'],
            'load_no' => $t_row['load_number'],
            'description' => $desc,
            'total_value' => $load_val,
            'received_amount' => $t_received,
            'load_debt' => $l_due,
            'given_extra' => 0.00,
            'type' => 'Load',
            'status' => $t_row['status']
        ];
    }
    $stmt->close();

    // 2. FETCH EXTRA NAYA (ADVANCES & DEDUCTIONS)
    $stmt2 = $conn->prepare("SELECT * FROM buyer_advances WHERE buyer_id = ? ORDER BY date_recorded ASC");
    $stmt2->bind_param("s", $selected_buyer); $stmt2->execute(); $adv_res = $stmt2->get_result();
    
    while ($a_row = $adv_res->fetch_assoc()) {
        $amt = floatval($a_row['amount']);
        $is_debt = ($a_row['type'] == 'Debt');

        $merged_history[] = [
            'timestamp' => strtotime($a_row['date_recorded'] . ' 00:00:01'),
            'date' => $a_row['date_recorded'],
            'ref' => $a_row['transaction_id'] ? "INV-".$a_row['transaction_id'] : "ADV-".$a_row['id'],
            'load_no' => '-',
            'description' => $a_row['description'],
            'total_value' => 0.00,
            'received_amount' => 0.00,
            'load_debt' => 0.00,
            'given_extra' => $is_debt ? $amt : -$amt,
            'type' => $a_row['type'],
            'status' => '-'
        ];
    }
    $stmt2->close();

    // Running Balance එක සෑදීම
    usort($merged_history, function($a, $b) { return $a['timestamp'] - $b['timestamp']; });

    $current_running_extra = 0;
    for ($i = 0; $i < count($merged_history); $i++) {
        if ($merged_history[$i]['type'] == 'Debt' || $merged_history[$i]['type'] == 'Deduction') {
            $current_running_extra += $merged_history[$i]['given_extra'];
        }
        $merged_history[$i]['remaining_extra'] = $current_running_extra;
    }

    $total_extra_naya_remaining = $current_running_extra;

    // අලුත්ම දත්ත උඩට එන ලෙස Sort කිරීම
    usort($merged_history, function($a, $b) { return $b['timestamp'] - $a['timestamp']; });

    $grand_total_due = $total_load_due + $total_extra_naya_remaining;
}
?>

<!DOCTYPE html>
<html lang="si">
<head>
    <meta charset="UTF-8">
    <title>Sehansa Coir Management - Buyer Profile</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://unpkg.com/lucide@latest"></script>
    <style>
        :root { --primary-brown: #5d4037; }
        body { font-family: 'Segoe UI', sans-serif; background-color: #f9f9f7; }
        .sidebar-expanded { width: 260px !important; }
        .nav-text { white-space: nowrap; opacity: 0; transition: opacity 0.2s; pointer-events: none; }
        .sidebar-expanded .nav-text { opacity: 1; pointer-events: auto; }
        .grid-table { border-collapse: collapse; width: 100%; background: white; }
        .grid-table th, .grid-table td { border: 1px solid #e5e7eb; padding: 12px 14px; text-align: left; }
        .grid-table th { background-color: #fdfdfb; color: var(--primary-brown); font-size: 11px; font-weight: 800; text-transform: uppercase; }
        
        /* PAID වුණු පේළි ඉරකින් කපා අළු පාට කිරීමට CSS */
        .row-paid { color: #9ca3af !important; background-color: #fcfcfc; }
        .row-paid td { color: #9ca3af !important; text-decoration: line-through; }
        .row-paid td font, .row-paid td span { text-decoration: line-through; }
    </style>
</head>
<body class="flex min-h-screen">

    <!-- Sidebar Navigation -->
    <aside id="sidebar" class="h-screen bg-[#5d4037] text-white w-20 fixed left-0 top-0 flex flex-col shadow-2xl transition-all duration-300 z-50 overflow-hidden">
        <div class="p-6 cursor-pointer flex items-center" onclick="toggleSidebar()">
            <i data-lucide="menu" class="w-8 h-8 text-green-400"></i><span class="nav-text ml-4 font-black text-green-400 text-xl">SEHANSA</span>
        </div>
        <nav class="flex-1 px-3 mt-6 space-y-4 flex flex-col h-[calc(100vh-100px)]">
            <a href="dataentry.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition">
                <i data-lucide="layout-dashboard"></i><span class="nav-text ml-4">Data Entry Form</span>
            </a>
            <a href="suppliers.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition">
               <i data-lucide="users"></i><span class="nav-text ml-4">Supplier Advance</span>
            </a>
            <a href="reports.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition">
                <i data-lucide="file-spreadsheet"></i><span class="nav-text ml-4">Reports & Records</span>
            </a>
            <a href="buyer_advances.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition">
                <i data-lucide="hand-coins"></i><span class="nav-text ml-4">Buyer Extra Naya</span>
            </a>
            <div class="flex items-center p-3 bg-[#2e7d32] rounded-2xl cursor-pointer">
                <i data-lucide="building-2"></i><span class="nav-text ml-4 font-bold">Buyer Details</span>
            </div>
        </nav>
    </aside>

    <!-- Main Content -->
    <main id="main-content" class="flex-1 ml-20 transition-all duration-300">
        <header class="bg-white border-b p-6 shadow-sm">
            <h1 class="text-xl font-black text-[#5d4037] uppercase">ගැනුම්කරුගේ ගිණුම් ප්‍රකාශනය (Buyer Statement)</h1>
        </header>

        <div class="p-6 md:p-10 max-w-7xl mx-auto space-y-8">
            
            <!-- Selector -->
            <div class="bg-white shadow-sm rounded-3xl border p-6">
                <form method="POST" action="" id="buyerForm">
                    <label class="block text-xs font-bold text-gray-400 uppercase mb-2">ගැනුම්කරු තෝරන්න</label>
                    <select name="buyer_id" onchange="document.getElementById('buyerForm').submit();" class="w-full border-2 p-3 rounded-xl uppercase font-black bg-gray-50 text-[#5d4037]">
                        <option value="">-- SELECT BUYER --</option>
                        <?php foreach($buyers_list as $b): ?>
                            <option value="<?php echo $b['buyer_id']; ?>" <?php echo $selected_buyer == $b['buyer_id'] ? 'selected' : ''; ?>><?php echo strtoupper($b['buyer_name']); ?> (<?php echo $b['buyer_id']; ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>

            <?php if(!empty($selected_buyer)): ?>
            <!-- Top Summary Widgets -->
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-4">
                <div class="bg-white p-4 rounded-2xl border shadow-sm flex items-center justify-between">
                    <div>
                        <p class="text-[10px] font-bold text-gray-400 uppercase">මුළු ලෝඩ්ස් සංඛ්‍යාව</p>
                        <p class="text-xl font-black text-blue-600 mt-1"><?php echo $total_loads; ?></p>
                    </div>
                </div>
                <div class="bg-white p-4 rounded-2xl border shadow-sm flex items-center justify-between">
                    <div>
                        <p class="text-[10px] font-bold text-gray-400 uppercase">මුළු ලෝඩ්ස් වටිනාකම</p>
                        <p class="text-sm font-black text-gray-700 mt-1">Rs. <?php echo number_format($total_value, 2); ?></p>
                    </div>
                </div>
                <div class="bg-white p-4 rounded-2xl border shadow-sm flex items-center justify-between">
                    <div>
                        <p class="text-[10px] font-bold text-gray-400 uppercase">ලෝඩ්ස් හිඟ ණය (Load Debt)</p>
                        <p class="text-base font-black text-orange-600 mt-1">Rs. <?php echo number_format($total_load_due, 2); ?></p>
                    </div>
                </div>
                <div class="bg-white p-4 rounded-2xl border shadow-sm flex items-center justify-between">
                    <div>
                        <p class="text-[10px] font-bold text-gray-400 uppercase">ඉතිරි අමතර ණය (Extra Naya)</p>
                        <p class="text-base font-black text-purple-600 mt-1">Rs. <?php echo number_format($total_extra_naya_remaining, 2); ?></p>
                    </div>
                </div>
                <div class="bg-white p-4 rounded-2xl border-b-4 border-b-red-500 shadow-sm flex items-center justify-between">
                    <div>
                        <p class="text-[10px] font-black text-red-500 uppercase">මුළු එකතුව (Total Due)</p>
                        <p class="text-lg font-black text-red-600 mt-1">Rs. <?php echo number_format($grand_total_due, 2); ?></p>
                    </div>
                </div>
            </div>

            <!-- Table Section -->
            <div class="space-y-4">
                <h2 class="text-sm font-black text-[#5d4037] flex items-center gap-2"><i data-lucide="history" class="text-green-600"></i> ගනුදෙනු සහ සියලුම ණය විස්තර ප්‍රකාශය</h2>
                <div class="bg-white rounded-[2rem] shadow-sm border overflow-hidden">
                    <div class="overflow-x-auto">
                        <table class="grid-table">
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Ref / Bill</th>
                                    <th>Load No</th>
                                    <th>Description / Reason</th>
                                    <th class="text-right">Total Value</th>
                                    <th class="text-right">Received</th>
                                    <th class="text-right text-orange-600 bg-orange-50/20">Load Debt (පරණ ණය)</th>
                                    <th class="text-right text-purple-600 bg-purple-50/20">Given Extra Naya (ලබාදුන් ණය)</th>
                                    <th class="text-right text-green-600 bg-green-50/20">Remaining Extra Naya (ඉතිරි ණය)</th>
                                    <th class="text-center">Status</th>
                                </tr>
                            </thead>
                            <tbody class="text-xs font-semibold text-gray-700">
                                <?php foreach($merged_history as $item): 
                                    $is_paid = (strcasecmp($item['status'], 'paid') === 0);
                                    $row_class = $is_paid ? 'row-paid' : '';
                                ?>
                                    <tr class="hover:bg-gray-50 <?php echo $row_class; ?>">
                                        <td class="font-bold"><?php echo $item['date']; ?></td>
                                        <td class="font-bold"><?php echo $item['ref']; ?></td>
                                        <td class="font-bold text-blue-600"><?php echo $item['load_no']; ?></td>
                                        <td class="text-gray-500 text-[11px]"><?php echo $item['description']; ?></td>
                                        
                                        <!-- Total Value (load_price) -->
                                        <td class="text-right"><?php echo $item['total_value'] > 0 ? "Rs. ".number_format($item['total_value'],2) : '-'; ?></td>
                                        
                                        <!-- Received Amount (calculated) -->
                                        <td class="text-right text-green-600"><?php echo $item['received_amount'] > 0 ? "Rs. ".number_format($item['received_amount'],2) : '-'; ?></td>
                                        
                                        <!-- Load Debt Column (due_money) -->
                                        <td class="text-right font-bold text-orange-600 bg-orange-50/10">
                                            <?php echo $item['load_debt'] > 0 ? "Rs. ".number_format($item['load_debt'],2) : '-'; ?>
                                        </td>
                                        
                                        <!-- Given Extra Naya Column -->
                                        <td class="text-right font-bold bg-purple-50/10 <?php echo $item['given_extra'] < 0 ? 'text-red-500':'text-purple-600'; ?>">
                                            <?php 
                                                if($item['given_extra'] > 0) { echo "Rs. ".number_format($item['given_extra'],2); }
                                                elseif($item['given_extra'] < 0) { echo "-Rs. ".number_format(abs($item['given_extra']),2); }
                                                else { echo '-'; }
                                            ?>
                                        </td>

                                        <!-- Remaining Extra Naya Column -->
                                        <td class="text-right font-black text-green-600 bg-green-50/10">
                                            <?php echo $item['remaining_extra'] > 0 ? "Rs. ".number_format($item['remaining_extra'],2) : '-'; ?>
                                        </td>

                                        <td class="text-center">
                                            <?php if($is_paid): ?>
                                                <span class="px-2 py-0.5 text-[9px] font-black bg-green-100 text-green-800 rounded-full">PAID</span>
                                            <?php elseif(strcasecmp($item['status'], 'pending') === 0): ?>
                                                <span class="px-2 py-0.5 text-[9px] font-black bg-amber-100 text-amber-800 rounded-full">PENDING</span>
                                            <?php else: ?>
                                                <span class="text-gray-400">-</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </main>

    <script>
        lucide.createIcons();
        function toggleSidebar() {
            const sb = document.getElementById('sidebar');
            document.getElementById('main-content').style.marginLeft = sb.classList.toggle('sidebar-expanded') ? "260px" : "80px";
        }
    </script>
</body>
</html>