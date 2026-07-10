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

// 1. ADD NEW PAYMENT / ADVANCE RECORD
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['add_supplier'])) {
    $sName = strtoupper(trim($_POST['supplierName']));
    $advance = floatval($_POST['advanceAmount']);
    $expected = 0; // ලෝඩ් ගණන අතින් දැමීම අවශ්‍ය නොවන නිසා 0 ලෙස ගබඩා වේ

    if (!empty($sName)) {
        $stmt = $conn->prepare("INSERT INTO suppliers (supplier_name, advance_amount, expected_loads, created_at) VALUES (?, ?, ?, NOW())");
        $stmt->bind_param("sdd", $sName, $advance, $expected);
        if ($stmt->execute()) {
            $message = "<div class='bg-green-100 border border-green-400 text-green-700 p-4 rounded-2xl mb-4 font-bold shadow-sm flex items-center gap-2'><i data-lucide='check-circle'></i> ගෙවීම් වාර්තාව සාර්ථකව ගබඩා විය!</div>";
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
        $message = "<div class='bg-red-100 border border-red-400 text-red-700 p-4 rounded-2xl mb-4 font-bold shadow-sm flex items-center gap-2'><i data-lucide='trash-2'></i> වාර්තාව සාර්ථකව ඉවත් කරන ลදී!</div>";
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

// --- 4. ADVANCED FIFO LEDGER RECONCILIATION ---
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
$payments_display_list = [];
$extra_loads_list = [];

foreach ($unique_suppliers as $current_sup) {
    // A. සැපයුම්කරුට කර ඇති මුළු ගෙවීම් (Payments) ලබා ගැනීම
    $stmt_pay = $conn->prepare("SELECT * FROM suppliers WHERE UPPER(TRIM(supplier_name)) = ? ORDER BY created_at ASC, id ASC");
    $stmt_pay->bind_param("s", $current_sup);
    $stmt_pay->execute();
    $res_pay = $stmt_pay->get_result();
    $sup_payments = [];
    $total_money_paid = 0;
    while($row = $res_pay->fetch_assoc()) {
        $row['consumed_value'] = 0;
        $row['matched_loads_list'] = [];
        $row['initial_debt_deducted'] = 0; 
        $sup_payments[] = $row;
        $total_money_paid += floatval($row['advance_amount']);
    }
    $stmt_pay->close();

    // B. සැපයුම්කරුගෙන් ලැබී ඇති සියලුම ලෝඩ්ස් (Loads) ලබා ගැනීම
    $stmt_tx = $conn->prepare("SELECT * FROM transactions WHERE UPPER(TRIM(supplier_name)) = ? ORDER BY received_date ASC, id ASC");
    $stmt_tx->bind_param("s", $current_sup);
    $stmt_tx->execute();
    $res_tx = $stmt_tx->get_result();
    $sup_loads = [];
    $total_loads_cost = 0;
    while($row = $res_tx->fetch_assoc()) { 
        $sup_loads[] = $row; 
        $total_loads_cost += floatval($row['load_price']);
    }
    $stmt_tx->close();

    // FIFO Logic: මුළු ගෙවූ මුදල් සංචිතයෙන් ලෝඩ්ස් එකින් එක පියවීම
    $remaining_pool_money = $total_money_paid;
    $fully_paid_count = 0;
    $unpaid_count = 0;
    $price_categories = []; 

    $pay_index = 0;
    $total_pay_records = count($sup_payments);

    foreach ($sup_loads as $load) {
        $load_price = floatval($load['load_price']);
        $price_key = "Rs. " . number_format($load_price, 2);

        // මිල කාණ්ඩ Dynamic ලෙස සකස් කිරීම
        if (!isset($price_categories[$price_key])) {
            $price_categories[$price_key] = [
                'total_incoming' => 0,
                'paid_count' => 0,
                'unpaid_count' => 0
            ];
        }
        $price_categories[$price_key]['total_incoming']++;

        $load_settled = false;

        // ගෙවීම් වාර්තා හරහා ලෝඩ් එක පියවීමට උත්සාහ කිරීම
        while ($pay_index < $total_pay_records) {
            $available_in_current_pay = $sup_payments[$pay_index]['advance_amount'] - $sup_payments[$pay_index]['consumed_value'];

            if ($available_in_current_pay >= $load_price) {
                $sup_payments[$pay_index]['consumed_value'] += $load_price;
                $sup_payments[$pay_index]['matched_loads_list'][] = $load;
                $fully_paid_count++;
                $price_categories[$price_key]['paid_count']++;
                $load_settled = true;
                break;
            } 
            elseif ($available_in_current_pay > 0) {
                $sup_payments[$pay_index]['consumed_value'] += $available_in_current_pay;
                $sup_payments[$pay_index]['matched_loads_list'][] = $load;
                $load_price -= $available_in_current_pay;
                $pay_index++; 
            } 
            else {
                $pay_index++;
            }
        }

        if (!$load_settled) {
            $unpaid_count++;
            $price_categories[$price_key]['unpaid_count']++;
            $extra_loads_list[] = $load; // සල්ලි මදි ලෝඩ්ස් Unallocated වගුවට යයි
        }
    }

    foreach ($sup_payments as $pay) {
        $payments_display_list[] = $pay;
    }

    $processed_suppliers_summary[$current_sup] = [
        'total_paid' => $total_money_paid,
        'total_loads_cost' => $total_loads_cost,
        'total_received_loads' => count($sup_loads),
        'fully_paid_loads' => $fully_paid_count,
        'unpaid_loads' => $unpaid_count,
        'final_balance' => $total_money_paid - $total_loads_cost,
        'price_breakdown' => $price_categories
    ];
}

$display_advances = array_reverse($payments_display_list);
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
            <a href="dataentry.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition">
                <i data-lucide="layout-dashboard"></i>
                <span class="nav-text ml-4">Data Entry Form</span>
            </a>
            <a href="reports.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition">
                <i data-lucide="file-spreadsheet"></i>
                <span class="nav-text ml-4">Reports & Records</span>
            </a>
            <div class="flex items-center p-3 bg-[#2e7d32] rounded-2xl cursor-pointer">
                <i data-lucide="users"></i>
                <span class="nav-text ml-4 font-bold">Supplier Advance</span>
            </div>
            <a href="buyer_details.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition">
                <i data-lucide="building-2"></i>
                <span class="nav-text ml-4">Buyer Details</span>
            </a>
            <a href="register.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition">
                <i data-lucide="user-plus"></i>
                <span class="nav-text ml-4">Register User</span>
            </a>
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
        <div id="summary-section" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-6 mb-6 hidden">
            <div class="bg-white p-6 rounded-3xl border border-gray-100 shadow-sm flex items-center justify-between">
                <div>
                    <p class="text-xs font-bold text-gray-400 uppercase tracking-wider">අපි ගෙවා ඇති මුළු මුදල</p>
                    <h3 id="card-advance" class="text-xl font-black text-gray-700 mt-1">Rs. 0.00</h3>
                </div>
                <div class="bg-blue-50 p-3 rounded-2xl text-blue-600"><i data-lucide="wallet"></i></div>
            </div>
            <div class="bg-white p-6 rounded-3xl border border-gray-100 shadow-sm flex items-center justify-between">
                <div>
                    <p class="text-xs font-bold text-gray-400 uppercase tracking-wider">පැමිණි මුළු ලෝඩ්ස් වටිනාකම</p>
                    <h3 id="card-received" class="text-xl font-black text-amber-700 mt-1">0</h3>
                </div>
                <div class="bg-amber-50 p-3 rounded-2xl text-amber-600"><i data-lucide="truck"></i></div>
            </div>
            <div class="bg-white p-6 rounded-3xl border border-gray-100 shadow-sm flex items-center justify-between">
                <div>
                    <p class="text-xs font-bold text-gray-400 uppercase tracking-wider">මුදල් පියවී ඇති ලෝඩ්ස් ගණන</p>
                    <h3 id="card-pending" class="text-xl font-black text-green-600 mt-1">0</h3>
                </div>
                <div class="bg-green-50 p-3 rounded-2xl text-green-600"><i data-lucide="check-square"></i></div>
            </div>
            <div class="bg-white p-6 rounded-3xl border border-gray-100 shadow-sm flex items-center justify-between">
                <div>
                    <p class="text-xs font-bold text-gray-400 uppercase tracking-wider">වත්මන් ශේෂය (Net Account Balance)</p>
                    <h3 id="card-balance" class="text-xl font-black text-gray-800 mt-1">Rs. 0.00</h3>
                </div>
                <div class="bg-purple-50 p-3 rounded-2xl text-purple-600"><i data-lucide="scale"></i></div>
            </div>
        </div>

        <!-- PRICE CATEGORY BREAKDOWN TABLE -->
        <div id="price-breakdown-section" class="bg-white p-6 rounded-[2rem] border shadow-sm mb-8 hidden">
            <h3 class="text-sm font-black text-[#5d4037] uppercase tracking-wider mb-3 flex items-center gap-2">
                <i data-lucide="tags" class="text-amber-600"></i> මිල ගණන් අනුව ලෝඩ්ස් සහ ගෙවීම් විස්තරය (Price Breakdown)
            </h3>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm font-medium">
                    <thead>
                        <tr class="border-b bg-gray-50 text-xs text-gray-500 uppercase">
                            <th class="p-3">මිල කාණ්ඩය (Load Price)</th>
                            <th class="p-3 text-center">පැමිණි මුළු ලෝඩ්ස් (Total Incoming)</th>
                            <th class="p-3 text-center text-green-600">මුදල් පියවූ ලෝඩ්ස් (Paid Loads)</th>
                            <th class="p-3 text-center text-red-600">ගෙවීමට ඇති ලෝඩ්ස් (Unpaid Loads)</th>
                        </tr>
                    </thead>
                    <tbody id="price-breakdown-rows"></tbody>
                </table>
            </div>
        </div>

        <!-- FORM SECTION -->
        <div class="bg-white shadow-md rounded-[2rem] border overflow-hidden mb-10">
            <div class="bg-[#5d4037] p-4 text-white font-bold flex items-center gap-2">
                <i data-lucide="banknote" class="text-green-400"></i> සැපයුම්කරුවන්ට කරන ලද ගෙවීම් ඇතුළත් කිරීම (Payments Form)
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
                    <label class="block text-sm font-bold text-gray-600 mb-1">Paid Amount / ගෙවූ මුදල (Rs.)</label>
                    <input type="number" step="0.01" name="advanceAmount" required class="w-full border-2 p-3 rounded-xl font-bold focus:ring-2 focus:ring-green-500 outline-none">
                </div>
                <div class="flex flex-col justify-end">
                    <button type="submit" name="add_supplier" class="bg-[#2e7d32] text-white font-bold px-6 py-3 rounded-xl shadow-md transition hover:bg-[#215c25] w-full">ගෙවීම් වාර්තාව සුරකින්න</button>
                </div>
            </form>
        </div>

        <!-- TABLE 1: PAYMENTS RECORD -->
        <div class="mb-10">
            <h2 class="text-lg font-black text-[#5d4037] mb-4 flex items-center gap-2"><i data-lucide="layers" class="text-green-600"></i> 1. සිදුකල ගෙවීම් සහ ලෝඩ්ස් පියවීම් (Payments & Ledger Allocation)</h2>
            <div class="bg-white rounded-[2rem] shadow-sm border overflow-hidden">
                <table class="grid-table">
                    <thead>
                        <tr>
                            <th>Payment Date</th>
                            <th>Supplier Name</th>
                            <th class="text-right">Amount Paid</th>
                            <th class="text-right">Consumed for Loads</th>
                            <th class="text-right">Payment Balance</th>
                            <th>Settled Loads Codes</th>
                            <th class="text-center">Action</th>
                        </tr>
                    </thead>
                    <tbody class="text-sm">
                        <?php foreach($display_advances as $s): 
                            $order_bal = $s['advance_amount'] - $s['consumed_value'];
                            $l_codes = [];
                            foreach($s['matched_loads_list'] as $ml) { $l_codes[] = $ml['load_number']; }
                        ?>
                        <tr class="border-b hover:bg-gray-50 font-medium">
                            <td class="p-4 text-xs text-gray-400 font-bold"><?php echo date('Y-m-d', strtotime($s['created_at'])); ?></td>
                            <td class="p-4 font-black uppercase text-[#5d4037]"><?php echo $s['supplier_name']; ?></td>
                            <td class="p-4 text-right font-bold text-blue-600">Rs. <?php echo number_format($s['advance_amount'], 2); ?></td>
                            <td class="p-4 text-right font-bold text-amber-700">Rs. <?php echo number_format($s['consumed_value'], 2); ?></td>
                            <td class="p-4 text-right font-black <?php echo ($order_bal >= 0) ? 'text-green-600':'text-red-600'; ?>">
                                Rs. <?php echo number_format($order_bal, 2); ?>
                            </td>
                            <td class="p-4 text-xs text-gray-500 font-semibold max-w-xs truncate">
                                <?php echo !empty($l_codes) ? implode(', ', $l_codes) : 'ලෝඩ්ස් පියවී නැත'; ?>
                            </td>
                            <td class="p-4 text-center">
                                <a href="suppliers.php?delete_id=<?php echo $s['id']; ?>" onclick="return confirm('මෙම ගෙවීම් වාර්තාව මකන්නද?')" class="text-red-500 bg-red-50 p-2 rounded-xl inline-flex items-center hover:bg-red-100">
                                    <i data-lucide="trash-2" class="w-4 h-4"></i>
                                </a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- TABLE 2: UNALLOCATED / UNPAID LOADS -->
        <div>
            <h2 class="text-lg font-black text-amber-800 mb-4 flex items-center gap-2"><i data-lucide="alert-circle" class="text-amber-600"></i> 2. මුදල් ගෙවීමට ඇති / ඉතිරි ලෝඩ්ස් (Unpaid & Extra Loads)</h2>
            <div class="bg-white rounded-[2rem] shadow-sm border overflow-hidden">
                <table class="grid-table">
                    <thead>
                        <tr class="bg-amber-50/20">
                            <th>Received Date</th>
                            <th>Supplier Name</th>
                            <th>Load Number</th>
                            <th class="text-right">Load Price (LKR)</th>
                            <th class="text-center">Status</th>
                            <th class="text-center">Action</th>
                        </tr>
                    </thead>
                    <tbody class="text-sm">
                        <?php if(empty($extra_loads_list)): ?>
                            <tr>
                                <td colspan="6" class="p-8 text-center font-bold text-gray-400 bg-gray-50/50">මුදල් ගෙවීමට ඉතිරි වෙනත් ලෝඩ්ස් කිසිවක් නැත. සියල්ල පියවා ඇත!</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach($extra_loads_list as $el): ?>
                            <tr class="border-b hover:bg-gray-50 font-medium">
                                <td class="p-4 text-xs font-bold text-gray-500"><?php echo date('Y-m-d', strtotime($el['received_date'])); ?></td>
                                <td class="p-4 font-black text-[#5d4037] uppercase"><?php echo $el['supplier_name']; ?></td>
                                <td class="p-4 font-bold text-blue-600"><?php echo $el['load_number']; ?></td>
                                <td class="p-4 text-right font-bold text-amber-700">Rs. <?php echo number_format($el['load_price'], 2); ?></td>
                                <td class="p-4 text-center">
                                    <span class="text-red-700 bg-red-100 px-3 py-1 rounded-full text-xs font-bold">UNPAID (මුදල් ගෙවා නැත)</span>
                                </td>
                                <td class="p-4 text-center">
                                    <a href="suppliers.php?delete_load_id=<?php echo $el['id']; ?>" onclick="return confirm('මෙම Load එක මකා දැමීමට අවශ්‍යද?')" class="text-red-500 bg-red-50 p-2 rounded-xl inline-flex items-center hover:bg-red-100">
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
            const breakdownSec = document.getElementById('price-breakdown-section');
            const breakdownRows = document.getElementById('price-breakdown-rows');

            if (!selectedSupplier || !supplierSummaries[selectedSupplier]) {
                summarySec.classList.add('hidden');
                breakdownSec.classList.add('hidden');
                return;
            }

            const data = supplierSummaries[selectedSupplier];

            // 1. CARDS UPDATE
            document.getElementById('card-advance').innerText = "Rs. " + data.total_paid.toLocaleString('en-US', {minimumFractionDigits: 2});
            document.getElementById('card-received').innerText = data.total_received_loads + " (Rs. " + data.total_loads_cost.toLocaleString('en-US', {minimumFractionDigits: 2}) + ")";
            document.getElementById('card-pending').innerText = data.fully_paid_loads + " Loads";
            
            const balCard = document.getElementById('card-balance');
            let netBalance = data.final_balance;
            
            if(netBalance >= 0) {
                balCard.innerText = "අපිට ඉතිරි: Rs. " + netBalance.toLocaleString('en-US', {minimumFractionDigits: 2});
                balCard.className = "text-xl font-black text-green-600 mt-1";
            } else {
                let debtAmount = Math.abs(netBalance);
                balCard.innerText = "හිඟ ණය: Rs. " + debtAmount.toLocaleString('en-US', {minimumFractionDigits: 2});
                balCard.className = "text-xl font-black text-red-600 mt-1";
            }

            // 2. DYNAMIC PRICE BREAKDOWN ROW GENERATION
            breakdownRows.innerHTML = "";
            for (const [price, info] of Object.entries(data.price_breakdown)) {
                let row = `
                    <tr class="border-b hover:bg-gray-50 font-semibold">
                        <td class="p-3 text-[#5d4037]">${price}</td>
                        <td class="p-3 text-center font-bold text-gray-700">${info.total_incoming}</td>
                        <td class="p-3 text-center text-green-600 font-bold">${info.paid_count}</td>
                        <td class="p-3 text-center text-red-500 font-bold">${info.unpaid_count}</td>
                    </tr>
                `;
                breakdownRows.innerHTML += row;
            }

            summarySec.classList.remove('hidden');
            breakdownSec.classList.remove('hidden');
        }

        function confirmLogout(event) {
            event.preventDefault(); 
            let response = confirm("ඔබට විශ්වාසද පද්ධතියෙන් ඉවත් වීමට අවශ්‍ය බව?");
            if (response) { window.location.href = "logout.php"; }
        }
    </script>
</body>
</html>