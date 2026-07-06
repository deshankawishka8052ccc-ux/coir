<?php
session_start();
// User ලොග් වෙලා නැත්නම් කෙලින්ම login.php පිටුවට හරවා යැවීම
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header("Location: login.php");
    exit;
}

$host = "localhost";
$username = "root"; 
$password = "";     
$dbname = "sehansa_coir";

$conn = new mysqli($host, $username, $password, $dbname);
if ($conn->connect_error) { die("Database Connection Failed: " . $conn->connect_error); }

$message = "";

// 1. ADD NEW ADVANCE ORDER
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['add_supplier'])) {
    $sName = strtoupper(trim($_POST['supplierName']));
    $advance = floatval($_POST['advanceAmount']);
    $expected = intval($_POST['expectedLoads']);

    if (!empty($sName)) {
        $stmt = $conn->prepare("INSERT INTO suppliers (supplier_name, advance_amount, expected_loads, created_at) VALUES (?, ?, ?, NOW())");
        $stmt->bind_param("sdd", $sName, $advance, $expected);
        if ($stmt->execute()) {
            $message = "<div class='bg-green-100 border border-green-400 text-green-700 p-4 rounded-2xl mb-4 font-bold shadow-sm flex items-center gap-2'><i data-lucide='check-circle'></i> නව Advance ඇණවුම සාර්ථකව ගබඩා විය!</div>";
        }
        $stmt->close();
    }
}

// 2. DELETE SUPPLIER ADVANCE RECORD
if (isset($_GET['delete_id'])) {
    $delete_id = intval($_GET['delete_id']);
    $stmt = $conn->prepare("DELETE FROM suppliers WHERE id = ?");
    $stmt->bind_param("i", $delete_id);
    if ($stmt->execute()) {
        $message = "<div class='bg-red-100 border border-red-400 text-red-700 p-4 rounded-2xl mb-4 font-bold shadow-sm flex items-center gap-2'><i data-lucide='trash-2'></i> Advance වාර්තාව සාර්ථකව ඉවත් කරන ලදී!</div>";
    }
    $stmt->close();
}

// 3. DELETE DIRECT LOAD RECORD
if (isset($_GET['delete_load_id'])) {
    $delete_load_id = intval($_GET['delete_load_id']);
    $stmt = $conn->prepare("DELETE FROM transactions WHERE id = ?");
    $stmt->bind_param("i", $delete_load_id);
    if ($stmt->execute()) {
        $message = "<div class='bg-red-100 border border-red-400 text-red-700 p-4 rounded-2xl mb-4 font-bold shadow-sm flex items-center gap-2'><i data-lucide='trash-2'></i> Direct Load වාර්තාව Database එකෙන් සාර්ථකව ඉවත් කරන ලදී!</div>";
    }
    $stmt->close();
}

// --- 4. CUMULATIVE CHRONOLOGICAL LEDGER RECONCILIATION ---
$supplier_names_res = $conn->query("
    SELECT UPPER(TRIM(supplier_name)) AS name FROM suppliers 
    UNION 
    SELECT UPPER(TRIM(supplier_name)) AS name FROM transactions WHERE supplier_name != '-'
    ORDER BY name ASC
");

$unique_suppliers = [];
while($s_row = $supplier_names_res->fetch_assoc()){
    if(!empty($s_row['name'])) { $unique_suppliers[] = $s_row['name']; }
}

$processed_suppliers_summary = []; 
$advances_display_list = [];
$extra_loads_list = [];

foreach ($unique_suppliers as $current_sup) {
    $stmt_adv = $conn->prepare("SELECT * FROM suppliers WHERE UPPER(TRIM(supplier_name)) = ? ORDER BY id ASC");
    $stmt_adv->bind_param("s", $current_sup);
    $stmt_adv->execute();
    $res_adv = $stmt_adv->get_result();
    $sup_advances = [];
    while($row = $res_adv->fetch_assoc()) {
        $row['consumed_value'] = 0;
        $row['matched_loads_list'] = [];
        $row['initial_debt_deducted'] = 0; 
        $sup_advances[] = $row;
    }
    $stmt_adv->close();

    $stmt_tx = $conn->prepare("SELECT * FROM transactions WHERE UPPER(TRIM(supplier_name)) = ? ORDER BY received_date ASC, id ASC");
    $stmt_tx->bind_param("s", $current_sup);
    $stmt_tx->execute();
    $res_tx = $stmt_tx->get_result();
    $sup_loads = [];
    while($row = $res_tx->fetch_assoc()) { $sup_loads[] = $row; }
    $stmt_tx->close();

    $adv_index = 0;
    $total_adv_count = count($sup_advances);
    $running_account_balance = 0; 

    if ($total_adv_count > 0) {
        $running_account_balance = $sup_advances[$adv_index]['advance_amount'];
    }

    foreach ($sup_loads as $load) {
        $load_price = floatval($load['load_price']);

        while ($running_account_balance < $load_price && ($adv_index + 1) < $total_adv_count) {
            $current_debt = ($running_account_balance < 0) ? abs($running_account_balance) : 0;
            $adv_index++; 
            if ($current_debt > 0) {
                $sup_advances[$adv_index]['initial_debt_deducted'] = $current_debt;
            }
            $running_account_balance += $sup_advances[$adv_index]['advance_amount'];
        }

        if ($adv_index < $total_adv_count) {
            $sup_advances[$adv_index]['consumed_value'] += $load_price;
            $sup_advances[$adv_index]['matched_loads_list'][] = $load;
            $running_account_balance -= $load_price; 
        } else {
            $running_account_balance -= $load_price;
            $extra_loads_list[] = $load;
        }
    }

    $total_adv_given = 0;
    $total_loads_received = count($sup_loads);
    $total_loads_expected = 0;
    $total_consumed = 0;

    foreach ($sup_advances as $adv) {
        $total_adv_given += $adv['advance_amount'];
        $total_loads_expected += $adv['expected_loads'];
        $total_consumed += $adv['consumed_value'];
        $advances_display_list[] = $adv; 
    }

    $processed_suppliers_summary[$current_sup] = [
        'total_advance' => $total_adv_given,
        'total_expected' => $total_loads_expected,
        'total_received' => $total_loads_received,
        'final_balance' => $running_account_balance 
    ];
}

$display_advances = array_reverse($advances_display_list);
?>

<!DOCTYPE html>
<html lang="si">
<head>
    <meta charset="UTF-8">
    <title>Sehansa Coir - Supplier Accounting Ledger</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://unpkg.com/lucide@latest"></script>
    <style>
        body { font-family: 'Segoe UI', sans-serif; background-color: #f9f9f7; }
        .sidebar-expanded { width: 260px !important; }
        .nav-text { white-space: nowrap; opacity: 0; transition: opacity 0.2s; pointer-events: none; }
        .sidebar-expanded .nav-text { opacity: 1; pointer-events: auto; }
        .grid-table { border-collapse: collapse; width: 100%; background: white; }
        .grid-table th, .grid-table td { border: 1px solid #e5e7eb; padding: 14px 16px; text-align: left; }
        .grid-table th { background-color: #fdfdfb; color: #5d4037; font-size: 11px; font-weight: 800; text-transform: uppercase; }
    </style>
</head>
<body class="flex min-h-screen">

    <!-- SIDEBAR (MENU) -->
    <aside id="sidebar" class="h-screen bg-[#5d4037] text-white w-20 fixed left-0 top-0 flex flex-col shadow-2xl transition-all duration-300 z-50 overflow-hidden">
        <div class="p-6 cursor-pointer flex items-center" onclick="toggleSidebar()">
            <i data-lucide="menu" class="w-8 h-8 text-green-400"></i>
            <span class="nav-text ml-4 font-black text-green-400 text-xl">SEHANSA</span>
        </div>
        <nav class="flex-1 px-3 mt-6 space-y-4">
            <!-- Data Entry Form Link -->
            <a href="dataentry.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition">
                <i data-lucide="layout-dashboard"></i>
                <span class="nav-text ml-4">Data Entry Form</span>
            </a>
            <!-- Reports & Records Link -->
            <a href="reports.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition">
                <i data-lucide="file-spreadsheet"></i>
                <span class="nav-text ml-4">Reports & Records</span>
            </a>
            <!-- Supplier Advance (Active Page) -->
            <div class="flex items-center p-3 bg-[#2e7d32] rounded-2xl cursor-pointer">
                <i data-lucide="users"></i>
                <span class="nav-text ml-4 font-bold">Supplier Advance</span>
            </div>
            <!-- Buyer Details Link -->
            <a href="buyer_details.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition">
                <i data-lucide="building-2"></i>
                <span class="nav-text ml-4">Buyer Details</span>
            </a>
            <!-- Register User Link -->
            <a href="register.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition">
                <i data-lucide="user-plus"></i>
                <span class="nav-text ml-4">Register User</span>
            </a>
            <!-- Log Out Link -->
            <a href="logout.php" onclick="return confirmLogout(event)" class="flex items-center p-3 hover:bg-red-700/80 rounded-2xl cursor-pointer transition text-red-200 hover:text-white mt-auto mb-4">
                <i data-lucide="log-out"></i>
                <span class="nav-text ml-4 font-bold">Log Out</span>
            </a>
        </nav>
    </aside>

    <!-- MAIN CONTENT -->
    <main id="main-content" class="flex-1 ml-20 p-6 lg:p-10 transition-all duration-300">
        <header class="mb-8">
            <h1 class="text-2xl font-black text-[#5d4037] uppercase">සැපයුම්කරුවන්ගේ ගිණුම්කරණ පුවරුව (Supplier Ledger)</h1>
        </header>

        <?php echo $message; ?>

        <!-- LIVE SUMMARY CARDS -->
        <div id="summary-section" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-6 mb-8 hidden">
            <div class="bg-white p-6 rounded-3xl border border-gray-100 shadow-sm flex items-center justify-between">
                <div>
                    <p class="text-xs font-bold text-gray-400 uppercase tracking-wider">ලබාදුන් මුළු Advance මුදල</p>
                    <h3 id="card-advance" class="text-xl font-black text-gray-700 mt-1">Rs. 0.00</h3>
                </div>
                <div class="bg-blue-50 p-3 rounded-2xl text-blue-600"><i data-lucide="wallet"></i></div>
            </div>
            <div class="bg-white p-6 rounded-3xl border border-gray-100 shadow-sm flex items-center justify-between">
                <div>
                    <p class="text-xs font-bold text-gray-400 uppercase tracking-wider">පැමිණි මුළු ලෝඩ්ස්</p>
                    <h3 id="card-received" class="text-xl font-black text-green-600 mt-1">0</h3>
                </div>
                <div class="bg-green-50 p-3 rounded-2xl text-green-600"><i data-lucide="check-square"></i></div>
            </div>
            <div class="bg-white p-6 rounded-3xl border border-gray-100 shadow-sm flex items-center justify-between">
                <div>
                    <p class="text-xs font-bold text-gray-400 uppercase tracking-wider">එන්න තියෙන ලෝඩ්ස්</p>
                    <h3 id="card-pending" class="text-xl font-black text-amber-600 mt-1">0</h3>
                </div>
                <div class="bg-amber-50 p-3 rounded-2xl text-amber-600"><i data-lucide="truck"></i></div>
            </div>
            <div class="bg-white p-6 rounded-3xl border border-gray-100 shadow-sm flex items-center justify-between">
                <div>
                    <p class="text-xs font-bold text-gray-400 uppercase tracking-wider">වර්තමාන ශේෂය (Net Account Balance)</p>
                    <h3 id="card-balance" class="text-xl font-black text-gray-800 mt-1">Rs. 0.00</h3>
                </div>
                <div class="bg-purple-50 p-3 rounded-2xl text-purple-600"><i data-lucide="scale"></i></div>
            </div>
        </div>

        <!-- FORM SECTION -->
        <div class="bg-white shadow-md rounded-[2rem] border overflow-hidden mb-10">
            <div class="bg-[#5d4037] p-4 text-white font-bold flex items-center gap-2">
                <i data-lucide="wallet" class="text-green-400"></i> Advance මුදල් / නව ඇණවුම් වෙන් කිරීම
            </div>
            <form method="POST" class="p-6 grid grid-cols-1 md:grid-cols-3 gap-6">
                <div>
                    <label class="block text-sm font-bold text-gray-600 mb-1">Supplier Name</label>
                    <select id="supplierSelect" name="supplierName" required onchange="updateLiveSummary()" class="w-full border-2 p-3 rounded-xl uppercase font-semibold focus:ring-2 focus:ring-green-500 outline-none bg-white">
                        <option value="">-- තෝරන්න (Select Supplier) --</option>
                        <?php foreach($unique_suppliers as $name): ?>
                            <option value="<?php echo $name; ?>"><?php echo $name; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block text-sm font-bold text-gray-600 mb-1">Advance Amount Given (Rs.)</label>
                    <input type="number" step="0.01" name="advanceAmount" required class="w-full border-2 p-3 rounded-xl font-bold focus:ring-2 focus:ring-green-500 outline-none">
                </div>
                <div>
                    <label class="block text-sm font-bold text-gray-600 mb-1">Expected Loads Count</label>
                    <input type="number" name="expectedLoads" required class="w-full border-2 p-3 rounded-xl font-bold focus:ring-2 focus:ring-green-500 outline-none">
                </div>
                <div class="md:col-span-3 text-right">
                    <button type="submit" name="add_supplier" class="bg-[#2e7d32] text-white font-bold px-6 py-3 rounded-xl shadow-md transition hover:bg-[#215c25]">ඇණවුම සුරකින්න</button>
                </div>
            </form>
        </div>

        <!-- TABLE 1: ADVANCE ORDERS -->
        <div class="mb-10">
            <h2 class="text-lg font-black text-[#5d4037] mb-4 flex items-center gap-2"><i data-lucide="layers" class="text-green-600"></i> 1. Advance ඇණවුම් සහ ගිණුම් පියවීම් (Advance & Debt Allocation)</h2>
            <div class="bg-white rounded-[2rem] shadow-sm border overflow-hidden">
                <table class="grid-table">
                    <thead>
                        <tr>
                            <th>Order Date</th>
                            <th>Supplier Name</th>
                            <th class="text-right">Advance Deposited</th>
                            <th class="text-right">Deducted Debt (පරණ ණය කැපීම)</th>
                            <th class="text-center">Expected Loads</th>
                            <th class="text-center">Received Loads</th>
                            <th class="text-right">Consumed Value (ලෝඩ්ස් වටිනාකම)</th>
                            <th class="text-right">Order Balance (ඇණවුමේ ශේෂය)</th>
                            <th>Passed Loads Codes</th>
                            <th class="text-center">Action</th>
                        </tr>
                    </thead>
                    <tbody class="text-sm">
                        <?php foreach($display_advances as $s): 
                            $rcv = count($s['matched_loads_list']);
                            $order_bal = $s['advance_amount'] - $s['initial_debt_deducted'] - $s['consumed_value'];
                            
                            $l_codes = [];
                            foreach($s['matched_loads_list'] as $ml) { $l_codes[] = $ml['load_number']; }
                        ?>
                        <tr class="border-b hover:bg-gray-50 font-medium">
                            <td class="p-4 text-xs text-gray-400 font-bold"><?php echo date('Y-m-d', strtotime($s['created_at'])); ?></td>
                            <td class="p-4 font-black uppercase text-[#5d4037]"><?php echo $s['supplier_name']; ?></td>
                            <td class="p-4 text-right font-bold text-blue-600">Rs. <?php echo number_format($s['advance_amount'], 2); ?></td>
                            <td class="p-4 text-right font-bold <?php echo ($s['initial_debt_deducted'] > 0) ? 'text-red-600 bg-red-50/50':'text-gray-400'; ?>">
                                Rs. <?php echo number_format($s['initial_debt_deducted'], 2); ?>
                            </td>
                            <td class="p-4 text-center font-bold bg-gray-50/50"><?php echo $s['expected_loads']; ?></td>
                            <td class="p-4 text-center text-green-600 font-bold"><?php echo $rcv; ?></td>
                            <td class="p-4 text-right font-bold text-amber-700">Rs. <?php echo number_format($s['consumed_value'], 2); ?></td>
                            <td class="p-4 text-right font-black <?php echo ($order_bal >= 0) ? 'text-green-600':'text-red-600'; ?>">
                                Rs. <?php echo number_format($order_bal, 2); ?>
                            </td>
                            <td class="p-4 text-xs text-gray-400 font-semibold max-w-xs truncate">
                                <?php echo !empty($l_codes) ? implode(', ', $l_codes) : 'නැත'; ?>
                            </td>
                            <td class="p-4 text-center">
                                <a href="suppliers.php?delete_id=<?php echo $s['id']; ?>" onclick="return confirm('මෙම Advance ඇණවුම මකන්නද?')" class="text-red-500 bg-red-50 p-2 rounded-xl inline-flex items-center hover:bg-red-100">
                                    <i data-lucide="trash-2" class="w-4 h-4"></i>
                                </a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- TABLE 2: DIRECT / EXTRA LOADS -->
        <div>
            <h2 class="text-lg font-black text-amber-800 mb-4 flex items-center gap-2"><i data-lucide="alert-circle" class="text-amber-600"></i> 2. Advance සීමාව ඉක්මවා (හෝ ඉන් ბාහිරව) පැමිණි ลෝඩ්ස් (Unallocated / Extra Loads)</h2>
            <div class="bg-white rounded-[2rem] shadow-sm border overflow-hidden">
                <table class="grid-table">
                    <thead>
                        <tr class="bg-amber-50/20">
                            <th>Received Date</th>
                            <th>Supplier Name</th>
                            <th>Load Number</th>
                            <th class="text-right">Load Price / වටිනාකම (LKR)</th>
                            <th class="text-center">Status</th>
                            <th class="text-center">Action</th>
                        </tr>
                    </thead>
                    <tbody class="text-sm">
                        <?php if(empty($extra_loads_list)): ?>
                            <tr>
                                <td colspan="6" class="p-8 text-center font-bold text-gray-400 bg-gray-50/50">Advance එකෙන් ბාහිරව ආපු වෙනත් Loads කිසිවක් නැත.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach($extra_loads_list as $el): ?>
                            <tr class="border-b hover:bg-gray-50 font-medium">
                                <td class="p-4 text-xs font-bold text-gray-500"><?php echo date('Y-m-d', strtotime($el['received_date'])); ?></td>
                                <td class="p-4 font-black text-[#5d4037] uppercase"><?php echo $el['supplier_name']; ?></td>
                                <td class="p-4 font-bold text-blue-600"><?php echo $el['load_number']; ?></td>
                                <td class="p-4 text-right font-bold text-amber-700">Rs. <?php echo number_format($el['load_price'], 2); ?></td>
                                <td class="p-4 text-center">
                                    <span class="text-red-700 bg-red-100 px-3 py-1 rounded-full text-xs font-bold">EXTRA LOAD (Advance එක ඉක්මවා ඇත)</span>
                                </td>
                                <td class="p-4 text-center">
                                    <a href="suppliers.php?delete_load_id=<?php echo $el['id']; ?>" onclick="return confirm('මෙම Direct Load එක Database එකෙන් මුළුමනින්ම මකා දැමීමට අවශ්‍යද?')" class="text-red-500 bg-red-50 p-2 rounded-xl inline-flex items-center hover:bg-red-100">
                                        <i data-lucide="trash-2" class="w-4 h-4"></i>
                                    </a>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    </main>

    <script>
        lucide.createIcons();

        function toggleSidebar() {
            const sb = document.getElementById('sidebar');
            const mc = document.getElementById('main-content');
            sb.classList.toggle('sidebar-expanded');
            mc.style.marginLeft = sb.classList.contains('sidebar-expanded') ? "260px" : "80px";
        }

        const supplierSummaries = <?php echo json_encode($processed_suppliers_summary); ?>;

        function updateLiveSummary() {
            const selectEl = document.getElementById('supplierSelect');
            const selectedSupplier = selectEl.value.toUpperCase().trim();
            const summarySec = document.getElementById('summary-section');

            if (!selectedSupplier || !supplierSummaries[selectedSupplier]) {
                summarySec.classList.add('hidden');
                return;
            }

            const data = supplierSummaries[selectedSupplier];
            
            let remainingExpected = data.total_expected - data.total_received;
            if(remainingExpected < 0) remainingExpected = 0; 

            document.getElementById('card-advance').innerText = "Rs. " + data.total_advance.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
            document.getElementById('card-received').innerText = data.total_received;
            document.getElementById('card-pending').innerText = remainingExpected;
            
            const balCard = document.getElementById('card-balance');
            let netBalance = data.final_balance;
            
            if(netBalance >= 0) {
                balCard.innerText = "Rs. " + netBalance.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
                balCard.className = "text-xl font-black text-green-600 mt-1";
            } else {
                let debtAmount = Math.abs(netBalance);
                balCard.innerText = "හිඟ ණය: Rs. " + debtAmount.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
                balCard.className = "text-xl font-black text-red-600 mt-1";
            }

            summarySec.classList.remove('hidden');
        }

        function confirmLogout(event) {
            event.preventDefault(); 
            let response = confirm("ඔබට විශ්වාසද පද්ධතියෙන් ඉවත් වීමට අවශ්‍ය බව?");
            if (response) { window.location.href = "logout.php"; }
        }
    </script>
</body>
</html>