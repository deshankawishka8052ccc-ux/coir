<?php
session_start();
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header("Location: login.php"); exit;
}

$host = "localhost"; $username = "root"; $password = ""; $dbname = "sehansa_coir";
$conn = new mysqli($host, $username, $password, $dbname);
if ($conn->connect_error) { die("Database Connection Failed: " . $conn->connect_error); }

// --- STATUS TOGGLE HANDLING ---
if (isset($_GET['toggle_status']) && isset($_GET['current_status'])) {
    $tx_id = intval($_GET['toggle_status']);
    $current_status = $_GET['current_status'];
    $new_status = ($current_status == 'Pending') ? 'Paid' : 'Pending';
    $paid_date = ($new_status == 'Paid') ? "'".date('Y-m-d')."'" : "NULL";
    
    $conn->query("UPDATE transactions SET status = '$new_status', paid_date = $paid_date WHERE id = $tx_id");
    header("Location: reports.php"); exit();
}

// --- MULTIPLE UNMERGE HANDLING (ලෝඩ් 3-4ක් වුණත් තිබ්බ තැනටම යැවීම) ---
if (isset($_GET['unmerge_id'])) {
    $target_id = intval($_GET['unmerge_id']);
    
    // මේ ලෝඩ් එක වෙනත් ප්‍රධාන ලෝඩ් එකකට එකතු කරලද තියෙන්නේ බලන්න
    $res = $conn->query("SELECT merged_with, backup_kilo, backup_due FROM transactions WHERE id = $target_id");
    if ($res && $row = $res->fetch_assoc()) {
        $main_id = intval($row['merged_with']);
        $original_kilo = floatval($row['backup_kilo']);
        $original_due = floatval($row['backup_due']);

        if ($main_id > 0) {
            // 1. ප්‍රධාන ලෝඩ් එකෙන් මේ ලෝඩ් එකේ කිලෝ සහ ණය අඩු කරන්න
            $conn->query("UPDATE transactions SET kilo = kilo - $original_kilo, due_money = due_money - $original_due WHERE id = $main_id");
            
            // 2. මේ ලෝඩ් එක ආපහු පරණ විදිහටම Pending කරලා, දත්ත යථා තත්ත්වයට පත් කිරීම
            $conn->query("UPDATE transactions SET kilo = $original_kilo, due_money = $original_due, status = 'Pending', paid_date = NULL, merged_with = NULL, backup_kilo = 0, backup_due = 0 WHERE id = $target_id");
        }
    }
    header("Location: reports.php"); exit();
}

// --- DATA DELETE HANDLING ---
if (isset($_GET['delete_id'])) {
    $delete_id = intval($_GET['delete_id']);
    // මකන ලෝඩ් එකට සැබැඳි සියලුම සබ්-ලෝඩ් ආපහු නිදහස් කරන්න
    $conn->query("UPDATE transactions SET kilo = backup_kilo, due_money = backup_due, status = 'Pending', paid_date = NULL, merged_with = NULL WHERE merged_with = $delete_id");
    $conn->query("DELETE FROM buyer_advances WHERE transaction_id = $delete_id");
    $conn->query("DELETE FROM transactions WHERE id = $delete_id");
    header("Location: reports.php"); exit();
}

// --- DATA UPDATE & MULTIPLE COMBINE HANDLING ---
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_record'])) {
    $tx_id = intval($_POST['editIndex']);
    $buyer_id = $_POST['editBuyerId'];
    $kilo = floatval($_POST['editKilo']);
    $price = floatval($_POST['editPrice']);
    $scale = floatval($_POST['editScale']);
    $debt = floatval($_POST['editDebt']); 
    $extra_naya = floatval($_POST['editExtraNaya']);
    $status = $_POST['editStatus'];
    $paid_date_query = ($status == 'Paid') ? "IFNULL(paid_date, CURDATE())" : "NULL";

    // 1. Kilo Drops සේව් කිරීම
    $conn->query("DELETE FROM load_drops WHERE transaction_id = $tx_id");
    if (isset($_POST['drop_kilos']) && is_array($_POST['drop_kilos'])) {
        $drop_dates = $_POST['drop_dates'];
        $drop_kilos = $_POST['drop_kilos'];
        for ($i = 0; $i < count($drop_kilos); $i++) {
            $d_date = !empty($drop_dates[$i]) ? $drop_dates[$i] : date('Y-m-d');
            $d_kilo = floatval($drop_kilos[$i]);
            if ($d_kilo > 0) {
                $stmt_drop = $conn->prepare("INSERT INTO load_drops (transaction_id, drop_date, kilo) VALUES (?, ?, ?)");
                $stmt_drop->bind_param("isd", $tx_id, $d_date, $d_kilo);
                $stmt_drop->execute();
                $stmt_drop->close();
            }
        }
    }

    // 2. MULTIPLE COMBINE LOGIC (ලෝඩ් 3, 4ක් ටික් කරලා තිබුණොත් ඒවා එකතු කිරීම)
    if (isset($_POST['chkCombine']) && isset($_POST['merge_targets']) && is_array($_POST['merge_targets'])) {
        foreach ($_POST['merge_targets'] as $target_id) {
            $t_id = intval($target_id);
            
            // කලින් Merge වෙලා නැති එකක් නම් විතරක් Merge කරන්න
            $check = $conn->query("SELECT merged_with, kilo, due_money FROM transactions WHERE id = $t_id");
            if($check && $cRow = $check->fetch_assoc()) {
                if(empty($cRow['merged_with'])) {
                    $t_kilo = floatval($cRow['kilo']);
                    $t_due = floatval($cRow['due_money']);
                    
                    // සබ් ලෝඩ් එකේ දත්ත බැකප් කර ශුන්‍ය කර Paid (Merged) තත්ත්වයට පත් කිරීම
                    $conn->query("UPDATE transactions SET backup_kilo = $t_kilo, backup_due = $t_due, kilo = 0, scale_fee = 0, due_money = 0, extra_naya = 0, status = 'Paid', paid_date = CURDATE(), merged_with = $tx_id WHERE id = $t_id");
                }
            }
        }
    }

    // 3. ප්‍රධාන Transaction එක Update කිරීම
    $stmt = $conn->prepare("UPDATE transactions SET kilo = ?, price = ?, scale_fee = ?, due_money = ?, extra_naya = ?, status = ?, paid_date = $paid_date_query WHERE id = ?");
    $stmt->bind_param("ddddssi", $kilo, $price, $scale, $debt, $extra_naya, $status, $tx_id);
    $stmt->execute();
    $stmt->close();

    // 4. Ledger Update
    $conn->query("DELETE FROM buyer_advances WHERE transaction_id = $tx_id AND type = 'Deduction'");
    if ($extra_naya > 0) {
        $desc = "බිල් අංක INV-" . $tx_id . " මඟින් අමතර ණය කපාහැරීම";
        $today = date('Y-m-d');
        $stmt_ledger = $conn->prepare("INSERT INTO buyer_advances (buyer_id, transaction_id, type, amount, description, date_recorded) VALUES (?, ?, 'Deduction', ?, ?, ?)");
        $stmt_ledger->bind_param("sidss", $buyer_id, $tx_id, $extra_naya, $desc, $today);
        $stmt_ledger->execute();
        $stmt_ledger->close();
    }

    header("Location: reports.php"); exit();
}

$selectedBuyer = isset($_GET['buyer_filter']) ? $_GET['buyer_filter'] : 'ALL';

// Totals Summary
$statQuery = "SELECT due_money, status, extra_naya, (kilo * price) - due_money - scale_fee - extra_naya AS net_paid FROM transactions";
if ($selectedBuyer !== 'ALL') { $statQuery .= " WHERE buyer_id = '" . $conn->real_escape_string($selectedBuyer) . "'"; }
$statResult = $conn->query($statQuery);
$totalDebt = 0; $pendingLoads = 0; $totalNetPaid = 0;
while ($st = $statResult->fetch_assoc()) {
    if ($st['status'] == 'Pending') { $totalDebt += $st['due_money']; $pendingLoads++; }
    $totalNetPaid += $st['net_paid'];
}

$sql = "SELECT t.*, b.buyer_name FROM transactions t JOIN buyers b ON t.buyer_id = b.buyer_id";
if ($selectedBuyer !== 'ALL') { $sql .= " WHERE t.buyer_id = '" . $conn->real_escape_string($selectedBuyer) . "'"; }
$sql .= " ORDER BY t.received_date DESC";
$result = $conn->query($sql);
$transactionsList = [];
while ($row = $result->fetch_assoc()) { 
    $tx_id = $row['id'];
    $dropRes = $conn->query("SELECT * FROM load_drops WHERE transaction_id = $tx_id ORDER BY drop_date ASC");
    $drops = [];
    while($dRow = $dropRes->fetch_assoc()) { $drops[] = $dRow; }
    $row['drops'] = $drops;
    $transactionsList[] = $row; 
}

$buyersList = [];
$buyersResult = $conn->query("SELECT DISTINCT buyer_id, buyer_name FROM buyers ORDER BY buyers.buyer_name ASC");
if ($buyersResult) { while ($bRow = $buyersResult->fetch_assoc()) { $buyersList[] = $bRow; } }
$conn->close();
?>

<!DOCTYPE html>
<html lang="si">
<head>
    <meta charset="UTF-8">
    <title>Sehansa Coir - Reports & Records</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://unpkg.com/lucide@latest"></script>
    <style>
        :root { --primary-brown: #5d4037; }
        body { font-family: 'Segoe UI', sans-serif; background-color: #f9f9f7; }
        .sidebar-expanded { width: 260px !important; }
        .nav-text { white-space: nowrap; opacity: 0; transition: opacity 0.2s; pointer-events: none; }
        .sidebar-expanded .nav-text { opacity: 1; pointer-events: auto; }
        .grid-table { border-collapse: collapse; width: 100%; background: white; }
        .grid-table th, .grid-table td { border: 1px solid #e5e7eb; padding: 12px 15px; }
        .grid-table th { background-color: #fdfdfb; color: var(--primary-brown); font-size: 11px; font-weight: 800; text-transform: uppercase; }
        @media print { 
            body * { visibility: hidden; } 
            #printInvoiceArea, #printInvoiceArea * { visibility: visible; } 
            #printInvoiceArea { position: absolute; left: 0; top: 0; width: 100%; background: white; color: black; } 
        }
    </style>
</head>
<body class="flex min-h-screen">

    <!-- Sidebar -->
    <aside id="sidebar" class="h-screen bg-[#5d4037] text-white w-20 fixed left-0 top-0 flex flex-col shadow-2xl transition-all duration-300 z-50 overflow-hidden">
        <div class="p-6 cursor-pointer flex items-center" onclick="toggleSidebar()">
            <i data-lucide="menu" class="w-8 h-8 text-green-400"></i><span class="nav-text ml-4 font-black text-green-400 text-xl">SEHANSA</span>
        </div>
        <nav class="flex-1 px-3 mt-6 space-y-4">
            <a href="dataentry.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition">
                <i data-lucide="layout-dashboard"></i><span class="nav-text ml-4">Data Entry Form</span>
            </a>
            <a href="suppliers.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition">
               <i data-lucide="users"></i><span class="nav-text ml-4">Supplier Advance</span>
            </a>
            <div class="flex items-center p-3 bg-[#2e7d32] rounded-2xl cursor-pointer">
                <i data-lucide="file-spreadsheet"></i><span class="nav-text ml-4 font-bold">Reports & Records</span>
            </div>
            <a href="buyer_advances.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition">
                <i data-lucide="hand-coins"></i><span class="nav-text ml-4">Buyer Extra Naya</span>
            </a>
            <a href="buyer_details.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition">
                <i data-lucide="building-2"></i><span class="nav-text ml-4">Buyer Details</span>
            </a>
        </nav>
    </aside>

    <!-- Main Content Area -->
    <main id="main-content" class="flex-1 ml-20 p-6 lg:p-10 transition-all duration-300">
        <header class="mb-10">
            <h1 class="text-2xl font-black text-[#5d4037] uppercase mb-6">විකුණුම් සහ ණය වාර්තා කළමනාකරණය</h1>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
                <div class="bg-white p-6 rounded-[2rem] shadow-sm border-b-4 border-red-500">
                    <p class="text-[10px] font-black text-gray-400 uppercase">මුළු ණය ඉතිරිය</p>
                    <h3 class="text-2xl font-black text-red-600">Rs. <?php echo number_format($totalDebt, 2); ?></h3>
                </div>
                <div class="bg-white p-6 rounded-[2rem] shadow-sm border-b-4 border-orange-500">
                    <p class="text-[10px] font-black text-gray-400 uppercase">නොලැබුණු ලෝඩ්</p>
                    <h3 class="text-2xl font-black text-orange-600"><?php echo $pendingLoads; ?> ලෝඩ්</h3>
                </div>
                <div class="bg-white p-6 rounded-[2rem] shadow-sm border-b-4 border-green-600">
                    <p class="text-[10px] font-black text-gray-400 uppercase text-right">මුළු ශුද්ධ ගෙවීම්</p>
                    <h3 class="text-2xl font-black text-[#2e7d32] text-right">Rs. <?php echo number_format($totalNetPaid, 2); ?></h3>
                </div>
            </div>
        </header>

        <!-- Filter Widget -->
        <div class="bg-white p-6 rounded-3xl shadow-sm mb-8 flex flex-wrap items-end gap-6 border border-gray-100">
            <div class="flex-1 min-w-[280px]">
                <label class="block text-[11px] font-black text-[#5d4037] uppercase mb-2">ගැනුම්කරු අනුව පෙරන්න</label>
                <form method="GET" action="">
                    <select name="buyer_filter" onchange="this.form.submit()" class="w-full bg-gray-50 border-2 border-gray-100 p-3 rounded-2xl font-bold text-gray-700">
                        <option value="ALL" <?php if($selectedBuyer == 'ALL') echo 'selected'; ?>>සියලුම ගැනුම්කරුවන්</option>
                        <?php foreach($buyersList as $bRow): ?>
                            <option value="<?php echo $bRow['buyer_id']; ?>" <?php if($selectedBuyer == $bRow['buyer_id']) echo 'selected'; ?>><?php echo $bRow['buyer_id'] . " - " . $bRow['buyer_name']; ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>
        </div>

        <!-- Main Table -->
        <div class="bg-white rounded-[2.5rem] shadow-sm border border-gray-100 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="grid-table w-full">
                    <thead>
                        <tr>
                            <th>Bill No</th><th>Date</th><th>Buyer Name</th><th>Load No</th><th>Kilos</th><th>Value</th><th class="text-red-500">Debt</th><th class="text-purple-600">Extra Naya</th><th>Scale</th><th class="text-green-700">Net Paid</th><th>Status</th><th>Actions</th>
                        </tr>
                    </thead>
                    <tbody class="text-sm">
                        <?php foreach($transactionsList as $item): 
                            $loadValue = $item['kilo'] * $item['price'];
                            $netPaid = $loadValue - $item['due_money'] - $item['scale_fee'] - $item['extra_naya'];
                            $invNo = !empty($item['invoice_number']) ? $item['invoice_number'] : "INV-".$item['id'];
                            
                            $merged_label = "";
                            if(!empty($item['merged_with'])) {
                                $merged_label = "<br><span class='text-[10px] text-purple-600 font-bold'>(Merged w/ INV-".$item['merged_with'].")</span>";
                                // 💡 මෙන්න මෙතනට තහවුරු කිරීමේ (Confirmation Alert) onclick ලොජික් එක එකතු කළා මචං!
                                $merged_label .= "<br><a href='reports.php?unmerge_id=".$item['id']."' onclick=\"return confirm('ඔබට විශ්වාසද මෙම ලෝඩ් එක ප්‍රධාන බිලෙන් ඉවත් කර (Unmerge) නැවත Pending තත්ත්වයට පත් කිරීමට අවශ්‍ය බව?');\" class='text-[10px] bg-red-500 text-white font-black px-2 py-0.5 rounded block mt-1 w-max mx-auto hover:bg-red-600'>Unmerge 🔄</a>";
                            }
                            
                            $dropCount = count($item['drops']);
                        ?>
                        <tr class="hover:bg-gray-50/50">
                            <td class="font-bold text-xs"><?php echo $invNo; ?></td>
                            <td><?php echo $item['received_date']; ?></td>
                            <td class="font-black text-xs">[<?php echo $item['buyer_id']; ?>] <?php echo $item['buyer_name']; ?></td>
                            <td class="font-bold text-green-700 text-center"><?php echo $item['load_number'] . $merged_label; ?></td>
                            
                            <td>
                                <span class="font-bold"><?php echo number_format($item['kilo']); ?> KG</span>
                                <?php if($dropCount > 0): ?>
                                    <button onclick="toggleDropRow(<?php echo $item['id']; ?>)" class="block text-[10px] bg-blue-100 text-blue-800 font-black px-2 py-0.5 rounded-full mt-1 hover:bg-blue-200">
                                        📊 <?php echo $dropCount; ?> Drops 👇
                                    </button>
                                <?php endif; ?>
                            </td>
                            
                            <td>Rs. <?php echo number_format($loadValue, 2); ?></td>
                            <td class="text-red-500 font-bold">Rs. <?php echo number_format($item['due_money'], 2); ?></td>
                            <td class="text-purple-600 font-bold bg-purple-50/50">Rs. <?php echo number_format($item['extra_naya'], 2); ?></td>
                            <td>Rs. <?php echo number_format($item['scale_fee'], 2); ?></td>
                            <td class="font-black text-green-700">Rs. <?php echo number_format($netPaid, 2); ?></td>
                            <td class="text-center">
                                <button onclick="confirmStatusToggle(<?php echo $item['id']; ?>, '<?php echo $item['status']; ?>')" class="px-2 py-1 rounded-full text-xs font-bold <?php echo ($item['status'] == 'Paid') ? 'bg-green-100 text-green-800' : 'bg-amber-100 text-amber-800'; ?>">
                                    <?php echo $item['status']; ?>
                                </button>
                            </td>
                            <td class="text-center">
                                <div class="flex gap-1 justify-center">
                                    <button onclick='printInvoice(<?php echo json_encode($item); ?>)' class="p-1 text-purple-600"><i data-lucide="printer" class="w-4 h-4"></i></button>
                                    <button onclick='openEdit(<?php echo json_encode($item); ?>, <?php echo json_encode($transactionsList); ?>)' class="p-1 text-blue-500"><i data-lucide="edit-3" class="w-4 h-4"></i></button>
                                    <a href="reports.php?delete_id=<?php echo $item['id']; ?>" onclick="return confirm('මකන්නද?')" class="p-1 text-red-400"><i data-lucide="trash-2" class="w-4 h-4"></i></a>
                                </div>
                            </td>
                        </tr>

                        <?php if($dropCount > 0): ?>
                        <tr id="dropRow-<?php echo $item['id']; ?>" class="hidden bg-blue-50/40">
                            <td colspan="12" class="p-4 border-l-4 border-blue-500">
                                <div class="flex flex-wrap gap-4 items-center">
                                    <span class="text-xs font-black text-blue-950 uppercase">📦 කිලෝ ලැබුණු වාර සටහන (Kilo Drop Timeline):</span>
                                    <?php foreach($item['drops'] as $drop): ?>
                                        <div class="bg-white border border-blue-200 px-3 py-1 rounded-xl shadow-sm text-xs">
                                            <span class="text-gray-500 font-semibold"><?php echo $drop['drop_date']; ?> :</span>
                                            <span class="font-black text-blue-700"><?php echo number_format($drop['kilo']); ?> KG</span>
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

    <!-- Modal Form -->
    <div id="editModal" class="fixed inset-0 bg-black/50 backdrop-blur-sm hidden z-[100] flex items-center justify-center p-4">
        <div class="bg-white w-full max-w-xl rounded-[2.5rem] shadow-2xl overflow-hidden max-h-[92vh] flex flex-col">
            <div class="bg-[#2e7d32] p-6 text-white flex justify-between items-center shrink-0">
                <h3 class="font-bold flex items-center gap-2"><i data-lucide="edit-3"></i> දත්ත සහ බහු-ලෝඩ් එකතු කිරීම් සංස්කරණය</h3>
                <button onclick="closeModal()" class="text-2xl font-bold">&times;</button>
            </div>
            
            <form method="POST" action="" class="overflow-y-auto flex-1">
                <div class="p-8 space-y-5">
                    <input type="hidden" id="editIndex" name="editIndex">
                    <input type="hidden" id="editBuyerId" name="editBuyerId">
                    
                    <div class="bg-purple-50 p-4 rounded-2xl border border-purple-100 grid grid-cols-2 gap-2 text-xs">
                        <div><span class="text-gray-500 block">මුළු අමතර ණය ඉතිරිය:</span><span id="lblTotalDebt" class="font-black text-purple-700 text-sm">Rs. 0.00</span></div>
                        <div><span class="text-gray-500 block">කැපීමෙන් පසු ඉතිරිය:</span><span id="lblRemainingDebt" class="font-black text-red-600 text-sm">Rs. 0.00</span></div>
                    </div>

                    <!-- KILO DROPS SECTION -->
                    <div class="bg-amber-50/60 p-5 rounded-3xl border border-amber-200/80 space-y-3">
                        <div class="flex justify-between items-center">
                            <span class="text-xs font-black text-amber-900 uppercase flex items-center gap-1"><i data-lucide="scale" class="w-4 h-4"></i> වාර අනුව කිලෝ එකතු කිරීම (Kilo Drops)</span>
                            <button type="button" onclick="addKiloDropField('', 0)" class="bg-amber-600 text-white font-black text-xs px-3 py-1.5 rounded-xl hover:bg-amber-700 flex items-center gap-1">+ Add Drop</button>
                        </div>
                        <div id="kiloDropsContainer" class="space-y-2"></div>
                    </div>

                    <!-- MULTIPLE COMBINE CHECKBOXES SECTION -->
                    <div class="bg-blue-50 p-5 rounded-3xl border border-blue-200 space-y-3">
                        <label class="flex items-center gap-2 cursor-pointer font-black text-xs text-blue-900 uppercase">
                            <input type="checkbox" id="chkCombine" name="chkCombine" onchange="toggleCombineSection()" class="w-4 h-4 rounded">
                            තවත් ලෝඩ් කිහිපයක් එකතු කරන්න (Combine Multiple Loads)
                        </label>
                        
                        <div id="combineDropdownArea" class="hidden bg-white p-3 rounded-2xl border border-blue-100 space-y-2 max-h-40 overflow-y-auto">
                            <span class="text-[10px] font-bold text-gray-400 block uppercase">එකතු කිරීමට කැමති ලෝඩ් තෝරන්න (Select Pending Loads):</span>
                            <div id="checkboxListContainer" class="space-y-2"></div>
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-4">
                        <div class="col-span-2">
                            <label class="text-[10px] font-bold text-gray-400 uppercase">මුළු කිලෝ (Kilo) - [Total Combined Sum]</label>
                            <input type="number" step="0.01" id="editKilo" name="editKilo" oninput="updateEditPreview()" class="w-full border p-3 rounded-xl font-black bg-gray-50 text-green-800 text-lg" readonly>
                        </div>
                        <div>
                            <label class="text-[10px] font-bold text-gray-400 uppercase">මිල (Price)</label>
                            <input type="number" step="0.01" id="editPrice" name="editPrice" oninput="updateEditPreview()" class="w-full border p-3 rounded-xl">
                        </div>
                        <div>
                            <label class="text-[10px] font-bold text-gray-400 uppercase">කිරුම් කුලිය</label>
                            <input type="number" step="0.01" id="editScale" name="editScale" oninput="updateEditPreview()" class="w-full border p-3 rounded-xl">
                        </div>
                        <div>
                            <label class="text-[10px] font-bold text-gray-400 uppercase">සාමාන්‍ය ණය (Due Money)</label>
                            <input type="number" step="0.01" id="editDebt" name="editDebt" oninput="updateEditPreview()" class="w-full border p-3 rounded-xl font-bold" readonly>
                        </div>
                        <div>
                            <label class="text-[10px] font-bold text-purple-600 uppercase">කපාහරින අමතර ණය</label>
                            <input type="number" step="0.01" id="editExtraNaya" name="editExtraNaya" oninput="updateEditPreview()" class="w-full border-2 border-purple-300 p-3 rounded-xl font-bold text-purple-700 bg-purple-50">
                        </div>
                        <div class="col-span-2">
                            <label class="text-[10px] font-bold text-gray-400 uppercase">තත්ත්වය (Status)</label>
                            <select id="editStatus" name="editStatus" class="w-full border p-3 rounded-xl font-bold">
                                <option value="Pending">Pending</option><option value="Paid">Paid</option>
                            </select>
                        </div>
                    </div>
                    
                    <div class="bg-green-50 p-4 rounded-2xl flex justify-between items-center">
                        <span class="text-xs font-bold text-green-700">New Net Paid:</span>
                        <span id="editPreviewNet" class="text-xl font-black text-green-800">Rs. 0.00</span>
                    </div>
                    <button type="submit" name="update_record" class="w-full bg-[#2e7d32] text-white font-bold py-4 rounded-2xl hover:bg-[#1b5e20] shrink-0">Update & Save</button>
                </div>
            </form>
        </div>
    </div>

    <!-- PRINT INVOICE AREA -->
    <div id="printInvoiceArea" class="hidden p-10 bg-white text-black">
        <div class="text-center border-b pb-4 mb-6">
            <h2 class="text-3xl font-black uppercase tracking-wider">SEHANSA COIR</h2>
            <p class="text-sm font-semibold text-gray-600">Coir Pith & Coconut Shell Supplier | Tel: 0778378758</p>
        </div>
        <div class="grid grid-cols-2 gap-y-2 text-xs border-b pb-4 mb-6">
            <div><p class="font-bold">Bill Invoice: <span id="p-inv"></span></p></div>
            <div><p class="font-bold">Date: <span id="p-date"></span></p></div>
            <div><p class="font-bold">Buyer Details: <span id="p-bname" class="uppercase"></span></p></div>
            <div><p class="font-bold">Load Number: <span id="p-loadno"></span></p></div>
        </div>
        
        <div id="p-drops-section" class="mb-4 hidden text-[11px] bg-gray-50 p-3 rounded border border-gray-300">
            <p class="font-bold text-xs mb-1">Kilo Drop Timeline (ලැබුණු වාර විස්තරය):</p>
            <div id="p-drops-list" class="grid grid-cols-2 gap-2"></div>
        </div>

        <table class="w-full text-left border border-black text-xs">
            <thead>
                <tr class="bg-gray-100 border-b border-black">
                    <th class="p-3 font-bold">Description</th><th class="p-3 font-bold text-right">Rate / Value</th>
                </tr>
            </thead>
            <tbody>
                <tr class="border-b"><td>Price Per 1 KG</td><td class="p-3 text-right font-bold text-purple-800" id="p-rate"></td></tr>
                <tr class="border-b"><td>Coir Load Value (මුළු කිලෝ ප්‍රමාණය: <span id="p-qty" class="font-bold"></span>)</td><td class="p-3 text-right" id="p-total"></td></tr>
                <tr class="border-b"><td>Scale Fee (-)</td><td class="p-3 text-right" id="p-scale"></td></tr>
                <tr class="border-b"><td>Due Amount / Old Debt (-)</td><td class="p-3 text-right text-red-600" id="p-debt"></td></tr>
                <tr class="border-b"><td class="font-bold text-purple-700">Extra Naya Deducted (-)</td><td class="p-3 text-right font-bold text-purple-700" id="p-extra-naya"></td></tr>
                <tr class="font-black bg-gray-50 text-sm">
                    <td class="p-3 border-t border-black">NET PAID AMOUNT:</td><td class="p-3 text-right text-green-700 border-t border-black" id="p-net"></td>
                </tr>
            </tbody>
        </table>
    </div>

    <script>
        lucide.createIcons();
        let globalBuyerDebt = 0;
        let currentItemOriginalKilo = 0;
        let currentItemOriginalDebt = 0; 

        function toggleSidebar() {
            const sb = document.getElementById('sidebar');
            document.getElementById('main-content').style.marginLeft = sb.classList.toggle('sidebar-expanded') ? "260px" : "80px";
        }

        function confirmStatusToggle(id, currentStatus) {
            if (confirm("තත්ත්වය වෙනස් කරන්නද?")) { window.location.href = `reports.php?toggle_status=${id}&current_status=${currentStatus}`; }
        }

        function toggleDropRow(id) {
            let row = document.getElementById(`dropRow-${id}`);
            row.classList.toggle('hidden');
        }

        function addKiloDropField(dateVal = '', kiloVal = 0) {
            let container = document.getElementById('kiloDropsContainer');
            let div = document.createElement('div');
            div.className = "flex gap-2 items-center drop-row bg-white p-2 rounded-xl border border-amber-100 shadow-sm";
            
            div.innerHTML = `
                <input type="date" name="drop_dates[]" value="${dateVal}" class="border p-2 rounded-lg text-xs font-semibold text-gray-700 flex-1">
                <input type="number" step="0.01" name="drop_kilos[]" value="${kiloVal}" oninput="calculateCombinedTotals()" class="drop-kilo-input border p-2 rounded-lg text-xs font-bold text-amber-900 w-32 text-right" placeholder="Kilo Amount">
                <button type="button" onclick="this.parentElement.remove(); calculateCombinedTotals();" class="text-red-500 hover:text-red-700 p-1 font-black text-sm">&times;</button>
            `;
            container.appendChild(div);
        }

        function calculateCombinedTotals() {
            let dropInputs = document.querySelectorAll('.drop-kilo-input');
            let baseKilo = 0;
            dropInputs.forEach(inp => { baseKilo += parseFloat(inp.value) || 0; });
            
            if(dropInputs.length === 0) { baseKilo = currentItemOriginalKilo; }

            let checkboxes = document.querySelectorAll('.merge-checkbox:checked');
            let extraKilo = 0;
            let extraDebt = 0;
            
            checkboxes.forEach(cb => {
                extraKilo += parseFloat(cb.dataset.kilo) || 0;
                extraDebt += parseFloat(cb.dataset.due) || 0;
            });

            document.getElementById('editKilo').value = (baseKilo + extraKilo).toFixed(2);
            document.getElementById('editDebt').value = (currentItemOriginalDebt + extraDebt).toFixed(2);
            
            updateEditPreview();
        }

        function openEdit(item, fullList) {
            document.getElementById('editIndex').value = item.id;
            document.getElementById('editBuyerId').value = item.buyer_id;
            document.getElementById('kiloDropsContainer').innerHTML = "";
            
            if(item.drops && item.drops.length > 0) {
                item.drops.forEach(dr => { addKiloDropField(dr.drop_date, dr.kilo); });
            }

            currentItemOriginalKilo = parseFloat(item.kilo) || 0;
            currentItemOriginalDebt = parseFloat(item.due_money) || 0;
            
            document.getElementById('editKilo').value = currentItemOriginalKilo;
            document.getElementById('editPrice').value = item.price;
            document.getElementById('editScale').value = item.scale_fee;
            document.getElementById('editDebt').value = currentItemOriginalDebt;

            let current_saved_deduction = parseFloat(item.extra_naya) || 0;
            document.getElementById('editExtraNaya').value = current_saved_deduction;
            document.getElementById('editStatus').value = item.status;

            document.getElementById('chkCombine').checked = false;
            document.getElementById('combineDropdownArea').classList.add('hidden');
            
            let cbContainer = document.getElementById('checkboxListContainer');
            cbContainer.innerHTML = '';
            
            let hasPendingLoads = false;
            fullList.forEach(obj => {
                if (obj.buyer_id === item.buyer_id && obj.id !== item.id && !obj.merged_with && obj.status === 'Pending') {
                    hasPendingLoads = true;
                    let div = document.createElement('div');
                    div.className = "flex items-center gap-3 p-2 bg-gray-50 rounded-xl border border-gray-100 hover:bg-blue-50/50 transition";
                    div.innerHTML = `
                        <input type="checkbox" name="merge_targets[]" value="${obj.id}" data-kilo="${obj.kilo}" data-due="${obj.due_money}" onchange="calculateCombinedTotals()" class="merge-checkbox w-4 h-4 text-blue-600 rounded">
                        <label class="text-xs font-semibold text-gray-700 cursor-pointer flex-1">
                            📦 <b>Load No: ${obj.load_number}</b> (${obj.received_date}) <br>
                            <span class="text-[11px] text-green-700 font-bold">${obj.kilo} KG</span> | <span class="text-[11px] text-red-500 font-bold">Debt: Rs.${parseFloat(obj.due_money).toFixed(2)}</span>
                        </label>
                    `;
                    cbContainer.appendChild(div);
                }
            });

            if(!hasPendingLoads) {
                cbContainer.innerHTML = '<p class="text-xs text-gray-400 font-semibold italic p-2">එකතු කිරීමට වෙනත් පෙන්ඩින් ලෝඩ් නැත.</p>';
            }

            fetch(`get_buyer_debt.php?buyer_id=${item.buyer_id}`)
                .then(res => res.json())
                .then(data => {
                    globalBuyerDebt = parseFloat(data.current_balance) + current_saved_deduction;
                    document.getElementById('lblTotalDebt').innerText = "Rs. " + globalBuyerDebt.toLocaleString(undefined,{minimumFractionDigits:2});
                    updateEditPreview();
                });

            document.getElementById('editModal').classList.remove('hidden');
        }

        function toggleCombineSection() {
            let isChecked = document.getElementById('chkCombine').checked;
            let area = document.getElementById('combineDropdownArea');
            if (isChecked) { area.classList.remove('hidden'); } 
            else { 
                area.classList.add('hidden'); 
                document.querySelectorAll('.merge-checkbox').forEach(cb => cb.checked = false);
                currentItemOriginalDebt = parseFloat(<?php echo isset($item['due_money']) ? $item['due_money'] : 0; ?>) || currentItemOriginalDebt;
                calculateCombinedTotals(); 
            }
        }

        function updateEditPreview() {
            let k = parseFloat(document.getElementById('editKilo').value) || 0;
            let p = parseFloat(document.getElementById('editPrice').value) || 0;
            let s = parseFloat(document.getElementById('editScale').value) || 0;
            let d = parseFloat(document.getElementById('editDebt').value) || 0;
            let ex = parseFloat(document.getElementById('editExtraNaya').value) || 0;

            if (ex > globalBuyerDebt) { ex = globalBuyerDebt; document.getElementById('editExtraNaya').value = ex; }

            let net = (k * p) - s - d - ex;
            let remDebt = globalBuyerDebt - ex;

            document.getElementById('editPreviewNet').innerText = "Rs. " + net.toLocaleString(undefined, {minimumFractionDigits: 2});
            document.getElementById('lblRemainingDebt').innerText = "Rs. " + remDebt.toLocaleString(undefined, {minimumFractionDigits: 2});
        }

        function closeModal() { document.getElementById('editModal').classList.add('hidden'); }

        function printInvoice(item) {
            let total = item.kilo * item.price;
            let exNaya = parseFloat(item.extra_naya) || 0;
            let net = total - parseFloat(item.due_money) - parseFloat(item.scale_fee) - exNaya;
            
            document.getElementById('p-inv').innerText = item.invoice_number || 'INV-'+item.id;
            document.getElementById('p-date').innerText = item.received_date;
            document.getElementById('p-bname').innerText = "[" + item.buyer_id + "] " + item.buyer_name;
            document.getElementById('p-loadno').innerText = item.load_number || '-';
            
            document.getElementById('p-rate').innerText = "Rs. " + parseFloat(item.price).toFixed(2);
            document.getElementById('p-qty').innerText = parseFloat(item.kilo).toLocaleString() + " KG";
            document.getElementById('p-total').innerText = "Rs. " + total.toFixed(2);
            document.getElementById('p-scale').innerText = "Rs. " + parseFloat(item.scale_fee).toFixed(2);
            document.getElementById('p-debt').innerText = "Rs. " + parseFloat(item.due_money).toFixed(2);
            document.getElementById('p-extra-naya').innerText = "Rs. " + exNaya.toFixed(2);
            document.getElementById('p-net').innerText = "Rs. " + net.toFixed(2);

            let dSec = document.getElementById('p-drops-section');
            let dList = document.getElementById('p-drops-list');
            dList.innerHTML = "";
            if(item.drops && item.drops.length > 0) {
                dSec.classList.remove('hidden');
                item.drops.forEach(dr => {
                    dList.innerHTML += `<div>📍 <b>${dr.drop_date}</b> : ${parseFloat(dr.kilo).toLocaleString()} KG</div>`;
                });
            } else {
                dSec.classList.add('hidden');
            }

            const printArea = document.getElementById('printInvoiceArea');
            printArea.classList.remove('hidden'); window.print(); printArea.classList.add('hidden');
        }
    </script>
</body>
</html>