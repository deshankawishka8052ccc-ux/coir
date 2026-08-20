<?php
session_start();
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header("Location: login.php");
    exit;
}

$host = "localhost";
$username = "root";
$password = "";
$dbname = "sehansa_coir"; 

$conn = new mysqli($host, $username, $password, $dbname);
if ($conn->connect_error) {
    die("Database Connection Failed: " . $conn->connect_error);
}

// --- STATUS TOGGLE HANDLING ---
if (isset($_GET['toggle_status']) && isset($_GET['current_status'])) {
    $tx_id = intval($_GET['toggle_status']);
    $current_status = $_GET['current_status'];
    $new_status = ($current_status == 'Pending') ? 'Paid' : 'Pending';
    $paid_date = ($new_status == 'Paid') ? "'" . date('Y-m-d') . "'" : "NULL";
    
    $conn->query("UPDATE transactions SET status = '$new_status', paid_date = $paid_date WHERE id = $tx_id");
    header("Location: reports.php");
    exit();
}

// --- MULTIPLE UNMERGE HANDLING ---
if (isset($_GET['unmerge_id'])) {
    $target_id = intval($_GET['unmerge_id']);
    
    $res = $conn->query("SELECT merged_with, backup_kilo, backup_due FROM transactions WHERE id = $target_id");
    if ($res && $row = $res->fetch_assoc()) {
        $main_id = intval($row['merged_with']);
        $original_kilo = floatval($row['backup_kilo']);
        $original_due = floatval($row['backup_due']);

        if ($main_id > 0) {
            $conn->query("UPDATE transactions SET kilo = kilo - $original_kilo, due_money = due_money - $original_due WHERE id = $main_id");
            $conn->query("UPDATE transactions SET kilo = $original_kilo, due_money = $original_due, status = 'Pending', paid_date = NULL, merged_with = NULL, backup_kilo = 0, backup_due = 0 WHERE id = $target_id");
        }
    }
    header("Location: reports.php");
    exit();
}

// --- DATA DELETE HANDLING ---
if (isset($_GET['delete_id'])) {
    $delete_id = intval($_GET['delete_id']);
    $conn->query("UPDATE transactions SET kilo = backup_kilo, due_money = backup_due, status = 'Pending', paid_date = NULL, merged_with = NULL WHERE merged_with = $delete_id");
    $conn->query("DELETE FROM buyer_advances WHERE transaction_id = $delete_id");
    $conn->query("DELETE FROM transactions WHERE id = $delete_id");
    header("Location: reports.php");
    exit();
}

// --- DATA UPDATE & MULTIPLE COMBINE HANDLING ---
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_record'])) {
    $tx_id = intval($_POST['editIndex']);
    $buyer_id = $_POST['editBuyerId'];
    $kilo = floatval($_POST['editKilo']);
    $price = floatval($_POST['editPrice']); // Fallback rate remains
    $scale = floatval($_POST['editScale']);
    $debt = floatval($_POST['editDebt']); 
    $extra_naya = floatval($_POST['editExtraNaya']);
    $status = $_POST['editStatus'];
    $paid_date_query = ($status == 'Paid') ? "IFNULL(paid_date, CURDATE())" : "NULL";

    $conn->query("DELETE FROM load_drops WHERE transaction_id = $tx_id");
    if (isset($_POST['drop_kilos']) && is_array($_POST['drop_kilos'])) {
        $drop_dates = $_POST['drop_dates'];
        $drop_kilos = $_POST['drop_kilos'];
        $drop_prices = $_POST['drop_prices']; 
        
        for ($i = 0; $i < count($drop_kilos); $i++) {
            $d_date = !empty($drop_dates[$i]) ? $drop_dates[$i] : date('Y-m-d');
            $d_kilo = floatval($drop_kilos[$i]);
            $d_price = floatval($drop_prices[$i]); 
            
            if ($d_kilo > 0) {
                $stmt_drop = $conn->prepare("INSERT INTO load_drops (transaction_id, drop_date, kilo, price) VALUES (?, ?, ?, ?)");
                $stmt_drop->bind_param("isdd", $tx_id, $d_date, $d_kilo, $d_price);
                $stmt_drop->execute();
                $stmt_drop->close();
            }
        }
    }

    if (isset($_POST['chkCombine']) && isset($_POST['merge_targets']) && is_array($_POST['merge_targets'])) {
        foreach ($_POST['merge_targets'] as $target_id) {
            $t_id = intval($target_id);
            $check = $conn->query("SELECT merged_with, kilo, due_money FROM transactions WHERE id = $t_id");
            if ($check && $cRow = $check->fetch_assoc()) {
                if (empty($cRow['merged_with'])) {
                    $t_kilo = floatval($cRow['kilo']);
                    $t_due = floatval($cRow['due_money']);
                    $conn->query("UPDATE transactions SET backup_kilo = $t_kilo, backup_due = $t_due, kilo = 0, scale_fee = 0, due_money = 0, extra_naya = 0, status = 'Paid', paid_date = CURDATE(), merged_with = $tx_id WHERE id = $t_id");
                }
            }
        }
    }

    $stmt = $conn->prepare("UPDATE transactions SET kilo = ?, price = ?, scale_fee = ?, due_money = ?, extra_naya = ?, status = ?, paid_date = $paid_date_query WHERE id = ?");
    $stmt->bind_param("ddddssi", $kilo, $price, $scale, $debt, $extra_naya, $status, $tx_id);
    $stmt->execute();
    $stmt->close();

    $conn->query("DELETE FROM buyer_advances WHERE transaction_id = $tx_id AND type = 'Deduction'");
    if ($extra_naya > 0) {
        $desc = "බිල් අංක INV-" . $tx_id . " මඟින් අමතර ණය කපාහැරීම";
        $today = date('Y-m-d');
        $stmt_ledger = $conn->prepare("INSERT INTO buyer_advances (buyer_id, transaction_id, type, amount, description, date_recorded) VALUES (?, ?, 'Deduction', ?, ?, ?)");
        $stmt_ledger->bind_param("sidss", $buyer_id, $tx_id, $extra_naya, $desc, $today);
        $stmt_ledger->execute();
        $stmt_ledger->close();
    }

    header("Location: reports.php");
    exit();
}

$selectedBuyer = isset($_GET['buyer_filter']) ? $_GET['buyer_filter'] : 'ALL';

$statQuery = "SELECT id, kilo, price, due_money, status, scale_fee, extra_naya FROM transactions";
if ($selectedBuyer !== 'ALL') {
    $statQuery .= " WHERE buyer_id = '" . $conn->real_escape_string($selectedBuyer) . "'";
}
$statResult = $conn->query($statQuery);
$totalDebt = 0;
$pendingLoads = 0;
$totalNetPaid = 0;

while ($st = $statResult->fetch_assoc()) {
    if ($st['status'] == 'Pending') {
        $totalDebt += $st['due_money'];
        $pendingLoads++;
    }
    
    $this_tx_id = $st['id'];
    $dropSumRes = $conn->query("SELECT SUM(kilo * price) AS drop_total FROM load_drops WHERE transaction_id = $this_tx_id");
    $dropSumRow = $dropSumRes->fetch_assoc();
    
    if ($dropSumRow && $dropSumRow['drop_total'] > 0) {
        $gross_val = floatval($dropSumRow['drop_total']);
    } else {
        $gross_val = $st['kilo'] * $st['price'];
    }
    
    $net_paid = $gross_val - $st['due_money'] - $st['scale_fee'] - $st['extra_naya'];
    $totalNetPaid += $net_paid;
}

$sql = "SELECT t.*, b.buyer_name FROM transactions t JOIN buyers b ON t.buyer_id = b.buyer_id";
if ($selectedBuyer !== 'ALL') {
    $sql .= " WHERE t.buyer_id = '" . $conn->real_escape_string($selectedBuyer) . "'";
}
$sql .= " ORDER BY t.received_date DESC";
$result = $conn->query($sql);
$transactionsList = [];

while ($row = $result->fetch_assoc()) { 
    $tx_id = $row['id'];
    
    // Load Drops Fetching
    $dropRes = $conn->query("SELECT * FROM load_drops WHERE transaction_id = $tx_id ORDER BY drop_date ASC");
    $drops = [];
    while ($dRow = $dropRes->fetch_assoc()) {
        $drops[] = $dRow;
    }
    $row['drops'] = $drops;
    
    // එකතු කරපු (Merged) අනෙකුත් බිල්පත් විස්තර ලබාගැනීම
    $mergedRes = $conn->query("SELECT id, invoice_number, load_number FROM transactions WHERE merged_with = $tx_id");
    $mergedBills = [];
    while ($mRow = $mergedRes->fetch_assoc()) {
        $mergedBills[] = $mRow;
    }
    $row['merged_bills'] = $mergedBills;

    $transactionsList[] = $row; 
}

$buyersList = [];
$buyersResult = $conn->query("SELECT DISTINCT buyer_id, buyer_name FROM buyers ORDER BY buyers.buyer_name ASC");
if ($buyersResult) {
    while ($bRow = $buyersResult->fetch_assoc()) {
        $buyersList[] = $bRow;
    }
}
$conn->close();
?>

<!DOCTYPE html>
<html lang="si">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sehansa Coir - Reports & Records</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://unpkg.com/lucide@latest"></script>
    <style>
        :root { --primary-brown: #5d4037; }
        body { font-family: 'Segoe UI', sans-serif; background-color: #f9f9f7; min-height: screen; }
        .sidebar-expanded { width: 260px !important; }
        .nav-text { white-space: nowrap; opacity: 0; transition: opacity 0.2s; pointer-events: none; }
        .sidebar-expanded .nav-text { opacity: 1; pointer-events: auto; }
        .grid-table { border-collapse: collapse; width: 100%; background: white; }
        .grid-table th, .grid-table td { border: 1px solid #e5e7eb; padding: 12px 15px; }
        .grid-table th { background-color: #fdfdfb; color: var(--primary-brown); font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.05em; }
        .modal-scrollbar::-webkit-scrollbar { width: 6px; }
        .modal-scrollbar::-webkit-scrollbar-track { background: #f1f1f1; }
        .modal-scrollbar::-webkit-scrollbar-thumb { background: #c1c1c1; border-radius: 10px; }
        
        /* 🖨️ HIGH FIDELITY THERMAL PRINTER (80mm) OPTIMIZATION CSS MATRIX */
        @media print { 
            @page {
                size: 80mm auto; 
                margin: 0mm;    
            }
            body * { 
                visibility: hidden; 
            } 
            #printInvoiceArea, #printInvoiceArea * { 
                visibility: visible; 
            } 
            #printInvoiceArea { 
                position: absolute; 
                left: 0; 
                top: 0; 
                width: 74mm; 
                padding: 2mm 2mm 10mm 2mm; 
                background: white; 
                color: black; 
                font-family: 'Courier New', Courier, monospace; 
                box-sizing: border-box;
            }
            html, body {
                background: #fff;
                margin: 0;
            }
        }
    </style>
</head>
<body class="flex">

    <!-- Sidebar Layout -->
    <aside id="sidebar" class="h-screen bg-[#5d4037] text-white w-20 fixed left-0 top-0 flex flex-col shadow-2xl transition-all duration-300 z-50 overflow-hidden">
        <div class="p-6 cursor-pointer flex items-center" onclick="toggleSidebar()">
            <i data-lucide="menu" class="w-8 h-8 text-green-400 shrink-0"></i>
            <span class="nav-text ml-4 font-black text-green-400 text-xl tracking-wider">SEHANSA</span>
        </div>
        <nav class="flex-1 px-3 mt-6 space-y-4">
            <a href="dataentry.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition group">
                <i data-lucide="layout-dashboard" class="shrink-0 group-hover:scale-110 transition-transform"></i>
                <span class="nav-text ml-4">Data Entry Form</span>
            </a>
            <a href="suppliers.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition group">
               <i data-lucide="users" class="shrink-0 group-hover:scale-110 transition-transform"></i>
               <span class="nav-text ml-4">Supplier Advance</span>
            </a>
            <div class="flex items-center p-3 bg-[#2e7d32] rounded-2xl cursor-pointer shadow-lg">
                <i data-lucide="file-spreadsheet" class="shrink-0 text-white"></i>
                <span class="nav-text ml-4 font-bold text-white">Reports & Records</span>
            </div>
            <a href="buyer_advances.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition group">
                <i data-lucide="hand-coins" class="shrink-0 group-hover:scale-110 transition-transform"></i>
                <span class="nav-text ml-4">Buyer Extra Naya</span>
            </a>
            <a href="buyer_details.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition group">
                <i data-lucide="building-2" class="shrink-0 group-hover:scale-110 transition-transform"></i>
                <span class="nav-text ml-4">Buyer Details</span>
            </a>
        </nav>
    </aside>

    <!-- Main Content Container -->
    <main id="main-content" class="flex-1 ml-20 p-6 lg:p-10 transition-all duration-300">
        <header class="mb-10 flex flex-col md:flex-row md:items-center md:justify-between gap-4">
            <div>
                <h1 class="text-2xl font-black text-[#5d4037] uppercase tracking-wide">විකුණුම් සහ ණය වාර්තා කළමනාකරණය</h1>
                <p class="text-xs text-gray-500 mt-1 font-semibold">සියලුම ගැනුම්කරුවන්ගේ බිල්පත් සහ ගෙවීම් පද්ධතිය</p>
            </div>
        </header>

        <!-- KPI Block Panel Architecture -->
        <section class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-8">
            <div class="bg-white p-6 rounded-[2rem] shadow-sm border border-gray-100 flex items-center justify-between border-b-4 border-b-red-500 hover:shadow-md transition-all">
                <div>
                    <p class="text-[10px] font-black text-gray-400 uppercase tracking-wider">මුළු ණය ඉතිරිය</p>
                    <h3 class="text-2xl font-black text-red-600 mt-1">Rs. <?php echo number_format($totalDebt, 2); ?></h3>
                </div>
                <div class="bg-red-50 p-4 rounded-2xl text-red-500"><i data-lucide="trending-down" class="w-6 h-6"></i></div>
            </div>
            <div class="bg-white p-6 rounded-[2rem] shadow-sm border border-gray-100 flex items-center justify-between border-b-4 border-b-orange-500 hover:shadow-md transition-all">
                <div>
                    <p class="text-[10px] font-black text-gray-400 uppercase tracking-wider">නොලැබුණු ලෝඩ් ප්‍රමාණය</p>
                    <h3 class="text-2xl font-black text-orange-600 mt-1"><?php echo $pendingLoads; ?> Loads</h3>
                </div>
                <div class="bg-orange-50 p-4 rounded-2xl text-orange-500"><i data-lucide="clock" class="w-6 h-6"></i></div>
            </div>
            <div class="bg-white p-6 rounded-[2rem] shadow-sm border border-gray-100 flex items-center justify-between border-b-4 border-b-green-600 hover:shadow-md transition-all">
                <div>
                    <p class="text-[10px] font-black text-gray-400 uppercase tracking-wider">මුළු ශුද්ධ ලැබීම්</p>
                    <h3 class="text-2xl font-black text-[#2e7d32] mt-1">Rs. <?php echo number_format($totalNetPaid, 2); ?></h3>
                </div>
                <div class="bg-green-50 p-4 rounded-2xl text-green-600"><i data-lucide="badge-check" class="w-6 h-6"></i></div>
            </div>
        </section>

        <!-- Filter Block -->
        <div class="bg-white p-6 rounded-3xl shadow-sm mb-8 flex flex-wrap items-end gap-6 border border-gray-100">
            <div class="flex-1 min-w-[280px]">
                <label class="block text-[11px] font-black text-[#5d4037] uppercase mb-2 tracking-wider flex items-center gap-1">
                    <i data-lucide="filter" class="w-3 h-3 text-gray-400"></i> ගැනුම්කරු අනුව පෙරන්න (Filter by Buyer)
                </label>
                <form method="GET" action="">
                    <select name="buyer_filter" onchange="this.form.submit()" class="w-full bg-gray-50 border-2 border-gray-100 p-3 rounded-2xl font-bold text-gray-700 outline-none focus:border-[#2e7d32] transition">
                        <option value="ALL" <?php if($selectedBuyer == 'ALL') echo 'selected'; ?>>සියලුම ගැනුම්කරුවන් (All Buyers)</option>
                        <?php foreach($buyersList as $bRow): ?>
                            <option value="<?php echo $bRow['buyer_id']; ?>" <?php if($selectedBuyer == $bRow['buyer_id']) echo 'selected'; ?>><?php echo $bRow['buyer_id'] . " - " . $bRow['buyer_name']; ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>
        </div>

        <!-- Master View Table Layer -->
        <div class="bg-white rounded-[2.5rem] shadow-sm border border-gray-100 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="grid-table w-full">
                    <thead>
                        <tr>
                            <th>Bill ID</th>
                            <th>Received Date</th>
                            <th>Buyer Identification</th>
                            <th>Load Number</th>
                            <th>Total Kilos</th>
                            <th>Gross Value</th>
                            <th class="text-red-500">Debt Deduction</th>
                            <th class="text-purple-600">Extra Naya</th>
                            <th>Scale Fee</th>
                            <th class="text-green-700">Net Paid</th>
                            <th>Status</th>
                            <th>Action Operations</th>
                        </tr>
                    </thead>
                    <tbody class="text-sm">
                        <?php foreach($transactionsList as $item): 
                            $loadValue = 0;
                            if (!empty($item['drops'])) {
                                foreach($item['drops'] as $dr) {
                                    $loadValue += (floatval($dr['kilo']) * floatval($dr['price'] ?? $item['price']));
                                }
                            } else {
                                $loadValue = $item['kilo'] * $item['price'];
                            }
                            
                            $netPaid = $loadValue - $item['due_money'] - $item['scale_fee'] - $item['extra_naya'];
                            $invNo = !empty($item['invoice_number']) ? $item['invoice_number'] : "INV-".$item['id'];
                            
                            $merged_label = "";
                            if(!empty($item['merged_with'])) {
                                $merged_label = "<br><span class='text-[10px] text-purple-600 font-bold'>(Merged w/ INV-".$item['merged_with'].")</span>";
                                $merged_label .= "<br><a href='reports.php?unmerge_id=".$item['id']."' onclick=\"return confirm('මෙම ලෝඩ් එක ප්‍රධාන බිලෙන් වෙන් කිරීමට (Unmerge) ඔබට ස්ථිරද?');\" class='text-[10px] bg-red-500 text-white font-black px-2 py-0.5 rounded block mt-1 w-max mx-auto hover:bg-red-600 transition shadow-sm'>Unmerge 🔄</a>";
                            }
                            
                            $dropCount = count($item['drops']);
                        ?>
                        <tr class="hover:bg-gray-50/50 transition">
                            <td class="font-bold text-xs text-gray-700"><?php echo $invNo; ?></td>
                            <td class="whitespace-nowrap text-gray-600"><?php echo $item['received_date']; ?></td>
                            <td class="font-black text-xs text-gray-800">[<?php echo $item['buyer_id']; ?>] <?php echo $item['buyer_name']; ?></td>
                            <td class="font-bold text-green-700 text-center whitespace-nowrap"><?php echo $item['load_number'] . $merged_label; ?></td>
                            
                            <td class="whitespace-nowrap">
                                <span class="font-bold text-gray-900"><?php echo number_format($item['kilo']); ?> KG</span>
                                <?php if($dropCount > 0): ?>
                                    <button onclick="toggleDropRow(<?php echo $item['id']; ?>)" class="block text-[10px] bg-blue-100 text-blue-800 font-black px-2 py-0.5 rounded-full mt-1 hover:bg-blue-200 transition">
                                        📊 <?php echo $dropCount; ?> Drops 👇
                                    </button>
                                <?php endif; ?>
                            </td>
                            
                            <td class="font-semibold text-gray-900">Rs. <?php echo number_format($loadValue, 2); ?></td>
                            <td class="text-red-500 font-bold">Rs. <?php echo number_format($item['due_money'], 2); ?></td>
                            <td class="text-purple-600 font-bold bg-purple-50/30">Rs. <?php echo number_format($item['extra_naya'], 2); ?></td>
                            <td class="text-gray-600">Rs. <?php echo number_format($item['scale_fee'], 2); ?></td>
                            <td class="font-black text-green-700 bg-green-50/20">Rs. <?php echo number_format($netPaid, 2); ?></td>
                            
                            <td class="text-center whitespace-nowrap">
                                <button onclick="confirmStatusToggle(<?php echo $item['id']; ?>, '<?php echo $item['status']; ?>')" class="px-2.5 py-1 rounded-full text-xs font-bold transition shadow-sm border <?php echo ($item['status'] == 'Paid') ? 'bg-green-100 text-green-800 border-green-200' : 'bg-amber-100 text-amber-800 border-amber-200'; ?>">
                                    <?php echo $item['status']; ?>
                                </button>
                            </td>
                            
                            <td class="text-center">
                                <div class="flex gap-1.5 justify-center">
                                    <button onclick='printInvoice(<?php echo json_encode($item); ?>)' class="p-1.5 text-purple-600 hover:bg-purple-50 rounded-lg transition" title="Print Bill"><i data-lucide="printer" class="w-4 h-4"></i></button>
                                    <button onclick='openEdit(<?php echo json_encode($item); ?>, <?php echo json_encode($transactionsList); ?>)' class="p-1.5 text-blue-500 hover:bg-blue-50 rounded-lg transition" title="Edit Records"><i data-lucide="edit-3" class="w-4 h-4"></i></button>
                                    <a href="reports.php?delete_id=<?php echo $item['id']; ?>" onclick="return confirm('මෙම වාර්තාව සම්පූර්ණයෙන්ම මකාදැමීමට ඔබට ස්ථිරද?')" class="p-1.5 text-red-400 hover:bg-red-50 rounded-lg transition" title="Delete Record"><i data-lucide="trash-2" class="w-4 h-4"></i></a>
                                </div>
                            </td>
                        </tr>

                        <?php if($dropCount > 0): ?>
                        <tr id="dropRow-<?php echo $item['id']; ?>" class="hidden bg-blue-50/40 transition">
                            <td colspan="12" class="p-4 border-l-4 border-blue-500">
                                <div class="flex flex-wrap gap-4 items-center">
                                    <span class="text-xs font-black text-blue-950 uppercase flex items-center gap-1"><i data-lucide="history" class="w-3.5 h-3.5 text-blue-600"></i> කිලෝ ලැබුණු වාර සටහන (Kilo Drop Timeline):</span>
                                    <?php foreach($item['drops'] as $drop): 
                                        $drop_p = floatval($drop['price'] ?? $item['price']);
                                    ?>
                                        <div class="bg-white border border-blue-100 px-3 py-1.5 rounded-xl shadow-sm text-xs flex flex-col gap-1">
                                            <div class="flex items-center gap-2">
                                                <span class="text-gray-400 font-semibold"><?php echo $drop['drop_date']; ?></span>
                                                <span class="font-black text-blue-700 bg-blue-50 px-2 py-0.5 rounded-md"><?php echo number_format($drop['kilo']); ?> KG</span>
                                            </div>
                                            <span class="text-[10px] font-bold text-gray-500">Rate: Rs.<?php echo number_format($drop_p, 2); ?> | Val: Rs.<?php echo number_format($drop['kilo'] * $drop_p, 2); ?></span>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endif; ?>

                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </main>

    <!-- Modal Form Component Panel Layout Setup -->
    <div id="editModal" class="fixed inset-0 bg-black/50 backdrop-blur-sm hidden RegalModalContext z-[100] flex items-center justify-center p-4">
        <div class="bg-white w-full max-w-2xl rounded-[2.5rem] shadow-2xl overflow-hidden max-h-[92vh] flex flex-col scale-95 transition-all duration-300">
            <header class="bg-[#2e7d32] p-6 text-white flex justify-between items-center shrink-0">
                <div class="flex items-center gap-3">
                    <i data-lucide="edit-3" class="w-5 h-5 text-green-300"></i>
                    <h3 class="font-bold text-lg">දත්ත සහ බහු-ලෝඩ් එකතු කිරීම් සංස්කරණය</h3>
                </div>
                <button onclick="closeModal()" class="text-2xl font-bold opacity-80 hover:opacity-100 transition">&times;</button>
            </header>
            
            <form method="POST" action="" class="overflow-y-auto flex-1 modal-scrollbar">
                <div class="p-8 space-y-6">
                    <input type="hidden" id="editIndex" name="editIndex">
                    <input type="hidden" id="editBuyerId" name="editBuyerId">
                    <input type="hidden" id="editPrice" name="editPrice" value="0"> <!-- Invisible Fallback Holder -->
                    
                    <div class="bg-purple-50 p-4 rounded-2xl border border-purple-100 grid grid-cols-2 gap-4 text-xs shadow-sm">
                        <div class="border-r border-purple-200/60">
                            <span class="text-gray-500 block font-semibold">මුළු අමතර ණය ඉතිරිය:</span>
                            <span id="lblTotalDebt" class="font-black text-purple-700 text-sm mt-0.5 block">Rs. 0.00</span>
                        </div>
                        <div class="pl-2">
                            <span class="text-gray-500 block font-semibold">කැපීමෙන් පසු ඉතිරිය:</span>
                            <span id="lblRemainingDebt" class="font-black text-red-600 text-sm mt-0.5 block">Rs. 0.00</span>
                        </div>
                    </div>

                    <div class="bg-amber-50/60 p-5 rounded-3xl border border-amber-200/80 space-y-3 shadow-inner">
                        <div class="flex justify-between items-center">
                            <span class="text-xs font-black text-amber-900 uppercase flex items-center gap-1">
                                <i data-lucide="layers" class="w-4 h-4 text-amber-700"></i> වාර අනුව කිලෝ එකතු කිරීම (Kilo Drops Matrix)
                            </span>
                            <button type="button" onclick="addKiloDropField('', 0, 0)" class="bg-amber-600 text-white font-black text-xs px-3 py-1.5 rounded-xl hover:bg-amber-700 transition flex items-center gap-1 shadow-sm">+ Add Drop</button>
                        </div>
                        <div id="kiloDropsContainer" class="space-y-1"></div>
                    </div>

                    <div class="bg-blue-50 p-5 rounded-3xl border border-blue-200 space-y-3 shadow-inner">
                        <label class="flex items-center gap-2.5 cursor-pointer font-black text-xs text-blue-900 uppercase">
                            <input type="checkbox" id="chkCombine" name="chkCombine" onchange="toggleCombineSection()" class="w-4 h-4 text-blue-600 border-gray-300 rounded focus:ring-blue-500">
                            තවත් ලෝඩ් කිහිපයක් එකතු කරන්න (Combine Multiple Loads)
                        </label>
                        
                        <div id="combineDropdownArea" class="hidden bg-white p-3 rounded-2xl border border-blue-100 space-y-2 max-h-40 overflow-y-auto modal-scrollbar shadow-inner">
                            <span class="text-[10px] font-black text-gray-400 block uppercase tracking-wider">එකතු කිරීමට කැමති ලෝඩ් තෝරන්න (Select Pending Loads):</span>
                            <div id="checkboxListContainer" class="space-y-2"></div>
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-4">
                        <div class="col-span-2">
                            <label class="text-[10px] font-bold text-gray-400 uppercase tracking-wider block mb-1.5">මුළු කිලෝ ගණන (Total Combined KG Sum)</label>
                            <input type="number" step="0.01" id="editKilo" name="editKilo" class="w-full border-2 border-gray-200 p-3 rounded-xl font-black bg-gray-50 text-green-800 text-lg outline-none" readonly>
                        </div>
                        <div>
                            <label class="text-[10px] font-bold text-gray-400 uppercase tracking-wider block mb-1.5">කිරුම් කුලිය (Scale Fee)</label>
                            <input type="number" step="0.01" id="editScale" name="editScale" oninput="calculateCombinedTotals()" class="w-full border-2 border-gray-200 p-3 rounded-xl font-bold text-gray-800 outline-none focus:border-green-600 transition">
                        </div>
                        <div>
                            <label class="text-[10px] font-bold text-gray-400 uppercase tracking-wider block mb-1.5">සාමාන්‍ය ණය (Due Money)</label>
                            <input type="number" step="0.01" id="editDebt" name="editDebt" class="w-full border-2 border-gray-200 p-3 rounded-xl font-black bg-gray-50 text-gray-700 outline-none" readonly>
                        </div>
                        <div class="col-span-2">
                            <label class="text-[10px] font-bold text-purple-600 uppercase tracking-wider block mb-1.5">කපාහරින අමතර ණය</label>
                            <input type="number" step="0.01" id="editExtraNaya" name="editExtraNaya" oninput="calculateCombinedTotals()" class="w-full border-2 border-purple-300 p-3 rounded-xl font-black text-purple-700 bg-purple-50 outline-none focus:border-purple-600 transition">
                        </div>
                        <div class="col-span-2">
                            <label class="text-[10px] font-bold text-gray-400 uppercase tracking-wider block mb-1.5">තත්ත්වය (Status)</label>
                            <select id="editStatus" name="editStatus" class="w-full border-2 border-gray-200 p-3 rounded-xl font-black text-gray-800 outline-none focus:border-green-600 transition">
                                <option value="Pending">Pending</option>
                                <option value="Paid">Paid</option>
                            </select>
                        </div>
                    </div>
                    
                    <div class="bg-green-50 p-4 rounded-2xl flex justify-between items-center border border-green-100 shadow-sm">
                        <span class="text-xs font-bold text-green-700">New Net Paid Amount Preview:</span>
                        <span id="editPreviewNet" class="text-xl font-black text-green-800">Rs. 0.00</span>
                    </div>
                    
                    <button type="submit" name="update_record" class="w-full bg-[#2e7d32] text-white font-bold py-4 rounded-2xl hover:bg-[#1b5e20] transition shadow-md shrink-0 uppercase tracking-wider text-sm">Update & Save Records</button>
                </div>
            </form>
        </div>
    </div>

    <!-- 🌟 THERMAL POS PRINTER RE-ARCHITECTED INVOICE RECEIPT CONTAINER 🌟 -->
    <div id="printInvoiceArea" class="hidden text-black">
        <div style="text-align: center; border-bottom: 1px dashed #000; padding-bottom: 4px; margin-bottom: 6px;">
            
            <!-- Logo area -->
            <div style="display: flex; justify-content: center; align-items: center; margin-bottom: 5px;">
                <img src="logo.jpeg" alt="Logo" style="width: 65px; height: auto; object-fit: contain;">
            </div>
            
            <h2 style="font-size: 25px; font-weight: 1000; margin: 0; letter-spacing: 1px; font-family: courier new;"><b>SEHANSA COIR</b></h2>
            <p style="font-size: 14px; font-weight: bold; margin: 2px 0 0 0; text-transform: uppercase;">Coir Pith & Shell Processing</p>
            <p style="font-size: 14px; margin: 1px 0 0 0;"><b>Tel: 0778378758</b></p>
        </div>
        
        <div style="font-size: 14px; line-height: 1.3; border-bottom: 1px dashed #000; padding-bottom: 4px; margin-bottom: 6px;">
            <div style="display: flex; justify-content: space-between;">
                <span><b>Bill ID:</b> <b id="p-inv"></b></span>
                <span id="p-date" style="font-weight: bold;"></span>
            </div>
            <div style="margin-top: 2px;">
                <span><b>Buyer:</b> <b id="p-bname"></b></span>
            </div>
            <div style="margin-top: 2px;">
                <span><b>Vehicle/Load ID:</b> <b id="p-loadno"></b></span>
            </div>
            <!-- එකතු කළ බිල්පත් අංක මුද්‍රණය වන නව කොටස (Combined Bills Area) -->
            <div id="p-combined-bills-area" style="margin-top: 2px; font-size: 12px; display: none;">
                <span style="color: #444;"><b>Combined Bills:</b> <b id="p-combined-list"></b></span>
            </div>
        </div>
        
        <!-- Drops Timeline Breakdown Plate for Receipt -->
        <div id="p-drops-section" style="margin-bottom: 6px; font-size: 9px; background: #f9f9f9; padding: 4px; border: 1px solid #ddd; border-radius: 4px; display: none;">
            <p style="font-weight: bold; margin: 0 0 3px 0; text-transform: uppercase; font-size: 9px;">Kilo Drops Breakdown:</p>
            <div id="p-drops-list" style="display: flex; flex-direction: column; gap: 2px;"></div>
        </div>

        <!-- Tight-fitted Content Ledger Table for 80mm Roll -->
        <table style="width: 100%; text-left; font-size: 16px; border-collapse: collapse;">
            <thead>
                <tr style="border-bottom: 1px solid #000; font-weight: bold;">
                    <th style="padding: 3px 0; text-align: left;">Description</th>
                    <th style="padding: 3px 0; text-align: right;">Amount</th>
                </tr>
            </thead>
            <tbody style="line-height: 1.4;">
                <tr>
                    <td style="padding: 3px 0; color: #000;"><b>Total Qty</b> (<span id="p-qty" style="font-weight: bold;"></span>)</td>
                    <td style="padding: 3px 0; text-align: right; font-weight: bold;" id="p-total"></td>
                </tr>
                <tr>
                    <td style="padding: 3px 0; color: #000;"><b>Scale Fee (-)</b></td>
                    <td style="padding: 3px 0; text-align: right; font-weight: bold;" id="p-scale"></td>
                </tr>
                <tr>
                    <td style="padding: 3px 0; color: #000;"><b>Due Money Deduction</b> (-)</td>
                    <td style="padding: 3px 0; text-align: right; color: red; font-weight: bold;" id="p-debt"></td>
                </tr>
                <tr>
                    <td style="padding: 3px 0; color: #000;"><b>Extra Naya Settlement (-)</b></td>
                    <td style="padding: 3px 0; text-align: right; color: purple; font-weight: bold;" id="p-extra-naya"></td>
                </tr>
                <tr style="border-top: 1px dashed #000; font-size: 16spx; font-weight: 900;">
                    <td style="padding: 5px 0; text-transform: uppercase;">Net Paid Sum:</td>
                    <td style="padding: 5px 0; text-align: right; font-size: 16px;" id="p-net"></td>
                </tr>
            </tbody>
        </table>
        
        <div style="margin-top: 25px; display: flex; justify-content: space-between; text-align: center; font-size: 9px;">
            <div style="border-top: 1px dotted #000; width: 32mm; margin-top: 15px;"><b>Prepared By</b></div>
            <div style="border-top: 1px dotted #000; width: 32mm; margin-top: 15px;"><b>Verified By</b></div>
        </div>
        
        <div style="text-align: center; font-size: 8px; color: #666; margin-top: 15px; font-weight: bold; text-transform: uppercase;"><b>
            Thank You! Come Again.<b>
        </div>
    </div>

    <!-- CORE JAVASCRIPT OBJECT CONTROLLER LOGIC ENGINE -->
    <script>
        lucide.createIcons();
        let globalBuyerDebt = 0;
        let currentItemOriginalKilo = 0;
        let currentItemOriginalDebt = 0; 

        function toggleSidebar() {
            const sb = document.getElementById('sidebar');
            const main = document.getElementById('main-content');
            if (sb.classList.toggle('sidebar-expanded')) {
                main.style.marginLeft = "260px";
            } else {
                main.style.marginLeft = "80px";
            }
        }

        function confirmStatusToggle(id, currentStatus) {
            if (confirm("තත්ත්වය වෙනස් කිරීමට ඔබට ස්ථිරද?")) { 
                window.location.href = `reports.php?toggle_status=${id}&current_status=${currentStatus}`; 
            }
        }

        function toggleDropRow(id) {
            let row = document.getElementById(`dropRow-${id}`);
            row.classList.toggle('hidden');
        }

        function addKiloDropField(dateVal = '', kiloVal = 0, priceVal = 0) {
            let container = document.getElementById('kiloDropsContainer');
            let div = document.createElement('div');
            div.className = "grid grid-cols-4 gap-2 items-center drop-row bg-white p-3 rounded-xl border border-amber-100 shadow-sm mb-2";
            
            div.innerHTML = `
                <div>
                    <label class="text-[9px] font-bold text-gray-400 block mb-0.5">Date</label>
                    <input type="date" name="drop_dates[]" value="${dateVal}" class="w-full border-2 border-gray-100 p-2 rounded-lg text-xs font-bold text-gray-700 outline-none focus:border-amber-500 transition">
                </div>
                <div>
                    <label class="text-[9px] font-bold text-gray-400 block mb-0.5">KG Amount</label>
                    <input type="number" step="0.01" name="drop_kilos[]" value="${kiloVal}" oninput="calculateCombinedTotals()" class="drop-kilo-input w-full border-2 border-gray-100 p-2 rounded-lg text-xs font-black text-amber-900 text-right outline-none focus:border-amber-500 transition" placeholder="KG">
                </div>
                <div>
                    <label class="text-[9px] font-bold text-gray-400 block mb-0.5">1KG Price</label>
                    <input type="number" step="0.01" name="drop_prices[]" value="${priceVal}" oninput="calculateCombinedTotals()" class="drop-price-input w-full border-2 border-gray-100 p-2 rounded-lg text-xs font-bold text-gray-800 text-right outline-none focus:border-amber-500 transition" placeholder="Rs.">
                </div>
                <div class="relative pr-6">
                    <label class="text-[9px] font-bold text-gray-400 block mb-0.5">Value (Rs.)</label>
                    <input type="text" class="drop-value-output w-full border-2 border-gray-50 bg-gray-50 p-2 rounded-lg text-xs font-black text-green-700 text-right outline-none" readonly value="0.00">
                    <button type="button" onclick="this.parentElement.parentElement.remove(); calculateCombinedTotals();" class="absolute right-0 top-6 text-red-400 hover:text-red-600 font-black text-lg transition">&times;</button>
                </div>
            `;
            container.appendChild(div);
            calculateCombinedTotals();
        }

        function calculateCombinedTotals() {
            let rows = document.querySelectorAll('.drop-row');
            let baseKilo = 0;
            let totalDropsValue = 0;

            rows.forEach(row => {
                let kiloInput = row.querySelector('.drop-kilo-input');
                let priceInput = row.querySelector('.drop-price-input');
                let valueOutput = row.querySelector('.drop-value-output');

                let kilo = parseFloat(kiloInput.value) || 0;
                let price = parseFloat(priceInput.value) || 0;
                
                let rowValue = kilo * price;
                valueOutput.value = rowValue.toFixed(2);

                baseKilo += kilo;
                totalDropsValue += rowValue;
            });
            
            if (rows.length === 0) { 
                baseKilo = currentItemOriginalKilo; 
            }

            let checkboxes = document.querySelectorAll('.merge-checkbox:checked');
            let extraKilo = 0;
            let extraDebt = 0;
            
            checkboxes.forEach(cb => {
                extraKilo += parseFloat(cb.dataset.kilo) || 0;
                extraDebt += parseFloat(cb.dataset.due) || 0;
            });

            document.getElementById('editKilo').value = (baseKilo + extraKilo).toFixed(2);
            document.getElementById('editDebt').value = (currentItemOriginalDebt + extraDebt).toFixed(2);
            
            updateEditPreview(totalDropsValue);
        }

        function openEdit(item, fullList) {
            const modal = document.getElementById('editModal');
            document.getElementById('editIndex').value = item.id;
            document.getElementById('editBuyerId').value = item.buyer_id;
            document.getElementById('kiloDropsContainer').innerHTML = "";
            
            currentItemOriginalKilo = parseFloat(item.kilo) || 0;
            currentItemOriginalDebt = parseFloat(item.due_money) || 0;
            
            document.getElementById('editKilo').value = currentItemOriginalKilo;
            document.getElementById('editPrice').value = item.price;
            document.getElementById('editScale').value = item.scale_fee;
            document.getElementById('editDebt').value = currentItemOriginalDebt;

            let current_saved_deduction = parseFloat(item.extra_naya) || 0;
            document.getElementById('editExtraNaya').value = current_saved_deduction;
            document.getElementById('editStatus').value = item.status;

            if (item.drops && item.drops.length > 0) {
                item.drops.forEach(dr => { 
                    addKiloDropField(dr.drop_date, dr.kilo, dr.price || item.price); 
                });
            } else {
                addKiloDropField('', currentItemOriginalKilo, item.price);
            }

            document.getElementById('chkCombine').checked = false;
            document.getElementById('combineDropdownArea').classList.add('hidden');
            
            let cbContainer = document.getElementById('checkboxListContainer');
            cbContainer.innerHTML = '';
            
            let hasPendingLoads = false;
            fullList.forEach(obj => {
                if (obj.buyer_id === item.buyer_id && obj.id !== item.id && !obj.merged_with && obj.status === 'Pending') {
                    hasPendingLoads = true;
                    let div = document.createElement('div');
                    div.className = "flex items-center gap-3 p-2.5 bg-gray-50 rounded-xl border border-gray-100 hover:bg-blue-50/50 transition cursor-pointer";
                    div.innerHTML = `
                        <input type="checkbox" name="merge_targets[]" value="${obj.id}" data-kilo="${obj.kilo}" data-due="${obj.due_money}" onchange="calculateCombinedTotals()" class="merge-checkbox w-4 h-4 text-blue-600 rounded border-gray-300">
                        <label class="text-xs font-semibold text-gray-700 cursor-pointer flex-1">
                            📦 <b>Load ID: ${obj.load_number}</b> (${obj.received_date}) <br>
                            <span class="text-[11px] text-green-700 font-black">${obj.kilo} KG</span> | <span class="text-[11px] text-red-500 font-bold">Debt: Rs.${parseFloat(obj.due_money).toFixed(2)}</span>
                        </label>
                    `;
                    cbContainer.appendChild(div);
                }
            });

            if (!hasPendingLoads) {
                cbContainer.innerHTML = '<p class="text-xs text-gray-400 font-bold italic p-2 text-center">එකතු කිරීමට වෙනත් පෙන්ඩින් ලෝඩ් සොයාගත නොහැක.</p>';
            }

            fetch(`get_buyer_debt.php?buyer_id=${item.buyer_id}`)
                .then(res => res.json())
                .then(data => {
                    globalBuyerDebt = parseFloat(data.current_balance) + current_saved_deduction;
                    document.getElementById('lblTotalDebt').innerText = "Rs. " + globalBuyerDebt.toLocaleString(undefined, {minimumFractionDigits: 2});
                    calculateCombinedTotals();
                });

            modal.classList.remove('hidden');
            setTimeout(() => { modal.firstElementChild.classList.remove('scale-95'); }, 10);
        }

        function toggleCombineSection() {
            let isChecked = document.getElementById('chkCombine').checked;
            let area = document.getElementById('combineDropdownArea');
            if (isChecked) { 
                area.classList.remove('hidden'); 
            } else { 
                area.classList.add('hidden'); 
                document.querySelectorAll('.merge-checkbox').forEach(cb => cb.checked = false);
                calculateCombinedTotals(); 
            }
        }

        function updateEditPreview(totalDropsValue = 0) {
            let k = parseFloat(document.getElementById('editKilo').value) || 0;
            let p = parseFloat(document.getElementById('editPrice').value) || 0;
            let s = parseFloat(document.getElementById('editScale').value) || 0;
            let d = parseFloat(document.getElementById('editDebt').value) || 0;
            let ex = parseFloat(document.getElementById('editExtraNaya').value) || 0;

            if (ex > globalBuyerDebt) { 
                ex = globalBuyerDebt; 
                document.getElementById('editExtraNaya').value = ex; 
            }

            let finalGrossValue = (totalDropsValue > 0) ? totalDropsValue : (k * p);

            let net = finalGrossValue - s - d - ex;
            let remDebt = globalBuyerDebt - ex;

            document.getElementById('editPreviewNet').innerText = "Rs. " + net.toLocaleString(undefined, {minimumFractionDigits: 2});
            document.getElementById('lblRemainingDebt').innerText = "Rs. " + remDebt.toLocaleString(undefined, {minimumFractionDigits: 2});
        }

        function closeModal() { 
            const modal = document.getElementById('editModal');
            modal.firstElementChild.classList.add('scale-95');
            setTimeout(() => { modal.classList.add('hidden'); }, 150);
        }

        function printInvoice(item) {
            let total = 0;
            let dSec = document.getElementById('p-drops-section');
            let dList = document.getElementById('p-drops-list');
            dList.innerHTML = "";
            
            if (item.drops && item.drops.length > 0) {
                dSec.style.display = 'block'; 
                item.drops.forEach(dr => {
                    let dr_p = parseFloat(dr.price || item.price);
                    let dr_val = parseFloat(dr.kilo) * dr_p;
                    total += dr_val;
                    dList.innerHTML += `<div style="border-bottom: 1px dotted #ccc; padding: 2px 0;">• <b>${dr.drop_date}</b> | ${parseFloat(dr.kilo).toLocaleString()} KG @ Rs.${dr_p.toFixed(2)} = <b>Rs.${dr_val.toFixed(2)}</b></div>`;
                });
            } else {
                dSec.style.display = 'none';
                total = item.kilo * item.price;
            }

            let exNaya = parseFloat(item.extra_naya) || 0;
            let net = total - parseFloat(item.due_money) - parseFloat(item.scale_fee) - exNaya;
            
            document.getElementById('p-inv').innerText = item.invoice_number || 'INV-' + item.id;
            document.getElementById('p-date').innerText = item.received_date;
            document.getElementById('p-bname').innerText = "[" + item.buyer_id + "] " + item.buyer_name;
            document.getElementById('p-loadno').innerText = item.load_number || '-';
            
            // --- COMBINED BILLS DISPLAY LOGIC ---
            let combinedArea = document.getElementById('p-combined-bills-area');
            let combinedList = document.getElementById('p-combined-list');
            
            if (item.merged_bills && item.merged_bills.length > 0) {
                let billNames = item.merged_bills.map(b => {
                    let bNo = b.invoice_number ? b.invoice_number : 'INV-' + b.id;
                    return `${bNo} (${b.load_number || '-'})`;
                }).join(', ');
                
                combinedList.innerText = billNames;
                combinedArea.style.display = 'block';
            } else {
                combinedArea.style.display = 'none';
                combinedList.innerText = '';
            }
            
            document.getElementById('p-qty').innerText = parseFloat(item.kilo).toLocaleString() + " KG";
            document.getElementById('p-total').innerText = "Rs. " + total.toFixed(2);
            document.getElementById('p-scale').innerText = "Rs. " + parseFloat(item.scale_fee).toFixed(2);
            document.getElementById('p-debt').innerText = "Rs. " + parseFloat(item.due_money).toFixed(2);
            document.getElementById('p-extra-naya').innerText = "Rs. " + exNaya.toFixed(2);
            document.getElementById('p-net').innerText = "Rs. " + net.toFixed(2);

            const printArea = document.getElementById('printInvoiceArea');
            printArea.classList.remove('hidden'); 
            window.print(); 
            printArea.classList.add('hidden');
        }
    </script>
</body>
</html>