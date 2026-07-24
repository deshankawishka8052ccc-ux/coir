<?php
session_start();
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header("Location: login.php"); exit;
}

$host = "localhost"; $username = "root"; $password = ""; $dbname = "sehansa_coir";
$conn = new mysqli($host, $username, $password, $dbname);
if ($conn->connect_error) { die("Database Connection Failed: " . $conn->connect_error); }

// --- AJAX REQUEST TO TOGGLE SETTLED STATUS ---
if (isset($_POST['action']) && $_POST['action'] === 'toggle_settle') {
    $advance_id = intval($_POST['advance_id']);
    $is_settled = intval($_POST['is_settled']);
    
    $stmt = $conn->prepare("UPDATE buyer_advances SET is_settled = ? WHERE id = ?");
    $stmt->bind_param("ii", $is_settled, $advance_id);
    if ($stmt->execute()) {
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false]);
    }
    $stmt->close();
    exit;
}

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
    $processed_transaction_deductions = [];

    // 1. FETCH TRANSACTIONS (LOADS)
    $stmt = $conn->prepare("SELECT * FROM transactions WHERE buyer_id = ? ORDER BY received_date ASC, id ASC");
    $stmt->bind_param("s", $selected_buyer); $stmt->execute(); $trans_res = $stmt->get_result();
    
    while ($t_row = $trans_res->fetch_assoc()) {
        $total_loads++;
        $this_tx_id = $t_row['id'];
        
        $dropSumRes = $conn->query("SELECT SUM(kilo * price) AS drop_total FROM load_drops WHERE transaction_id = $this_tx_id");
        $dropSumRow = $dropSumRes->fetch_assoc();
        
        if ($dropSumRow && $dropSumRow['drop_total'] > 0) {
            $load_val = floatval($dropSumRow['drop_total']);
        } else {
            $load_val = floatval($t_row['kilo']) * floatval($t_row['price']);
        }
        
        $l_due = floatval($t_row['due_money']);
        $scale_fee = floatval($t_row['scale_fee']);
        $extra_naya_deduction = floatval($t_row['extra_naya']);
        
        $t_received = $load_val - $l_due - $scale_fee - $extra_naya_deduction; 
        
        $total_value += $load_val;
        $total_received += $t_received;
        
        if (strcasecmp($t_row['status'], 'paid') !== 0) {
            $total_load_due += $l_due;
        }

        $desc = "Load Record";
        if (floatval($t_row['kilo']) > 0) {
            $desc .= " (Total: " . number_format($t_row['kilo']) . " KG)";
        }

        $ref_name = !empty($t_row['invoice_number']) ? $t_row['invoice_number'] : "INV-".$t_row['id'];
        if ($extra_naya_deduction > 0) {
            $desc .= " - බිල් අංක " . $ref_name . " මඟින් අමතර ණය කපාහැරීම";
            $processed_transaction_deductions[$this_tx_id] = true;
        }

        $merged_history[] = [
            'id' => $t_row['id'],
            'timestamp' => strtotime($t_row['received_date']),
            'db_id' => $t_row['id'],
            'priority' => 2,
            'date' => $t_row['received_date'],
            'ref' => $ref_name,
            'load_no' => $t_row['load_number'],
            'description' => $desc,
            'total_value' => $load_val,
            'received_amount' => $t_received,
            'load_debt' => $l_due,
            'given_extra' => 0.00,
            'extra_naya_deduction' => $extra_naya_deduction,
            'type' => 'Load',
            'status' => $t_row['status'],
            'is_settled' => false,
            'manual_settled' => false
        ];
    }
    $stmt->close();

    // 2. FETCH EXTRA NAYA (ADVANCES & DEDUCTIONS)
    $stmt2 = $conn->prepare("SELECT * FROM buyer_advances WHERE buyer_id = ? ORDER BY date_recorded ASC, id ASC");
    $stmt2->bind_param("s", $selected_buyer); $stmt2->execute(); $adv_res = $stmt2->get_result();
    
    while ($a_row = $adv_res->fetch_assoc()) {
        $amt = floatval($a_row['amount']);
        $is_debt = ($a_row['type'] == 'Debt');
        $tx_id = $a_row['transaction_id'];
        $db_settled = (isset($a_row['is_settled']) && $a_row['is_settled'] == 1);

        if (!$is_debt && !empty($tx_id) && isset($processed_transaction_deductions[$tx_id])) {
            continue; 
        }

        $adv_ref = $tx_id ? "INV-".$tx_id : "ADV-".$a_row['id'];
        
        $desc = $a_row['description'];
        if (empty($desc)) {
            $desc = !$is_debt ? "බිල් අංක " . $adv_ref . " මඟින් අමතර ණය කපාහැරීම" : "අමතර ණය ලබාගැනීම";
        }

        $merged_history[] = [
            'id' => $a_row['id'],
            'timestamp' => strtotime($a_row['date_recorded']),
            'db_id' => $a_row['id'],
            'priority' => $is_debt ? 1 : 3,
            'date' => $a_row['date_recorded'],
            'ref' => $adv_ref,
            'load_no' => '-',
            'description' => $desc,
            'total_value' => 0.00,
            'received_amount' => 0.00,
            'load_debt' => 0.00,
            'given_extra' => $is_debt ? $amt : 0.00,
            'extra_naya_deduction' => !$is_debt ? $amt : 0.00,
            'type' => $a_row['type'],
            'status' => '-',
            'is_settled' => $db_settled, 
            'manual_settled' => $db_settled 
        ];
    }
    $stmt2->close();

    // --- CHRONOLOGICAL SORTING FOR FIFO ---
    usort($merged_history, function($a, $b) {
        if ($a['timestamp'] == $b['timestamp']) {
            if ($a['priority'] == $b['priority']) { return $a['db_id'] - $b['db_id']; }
            return $a['priority'] - $b['priority'];
        }
        return $a['timestamp'] - $b['timestamp'];
    });

    // --- FIFO ENGINE WITH MANUAL OVERRIDE AWARENESS ---
    $active_debts = []; 
    $running_extra_naya = 0;

    for ($i = 0; $i < count($merged_history); $i++) {
        
        if ($merged_history[$i]['type'] == 'Debt') {
            if (!$merged_history[$i]['manual_settled']) {
                $running_extra_naya += $merged_history[$i]['given_extra'];
                
                $active_debts[] = [
                    'history_index' => $i,
                    'total_amount' => $merged_history[$i]['given_extra'],
                    'remaining' => $merged_history[$i]['given_extra']
                ];
            } else {
                $merged_history[$i]['is_settled'] = true;
            }
        }
        
        $deduction = 0;
        if ($merged_history[$i]['type'] == 'Deduction') {
            $deduction = $merged_history[$i]['extra_naya_deduction'];
        } elseif ($merged_history[$i]['type'] == 'Load') {
            $deduction = $merged_history[$i]['extra_naya_deduction'];
        }

        if ($deduction > 0) {
            $running_extra_naya -= $deduction;
            
            foreach ($active_debts as &$ad) {
                if ($ad['remaining'] > 0) {
                    if ($deduction >= $ad['remaining']) {
                        $deduction -= $ad['remaining'];
                        $ad['remaining'] = 0;
                        $merged_history[$ad['history_index']]['is_settled'] = true;
                    } else {
                        $ad['remaining'] -= $deduction;
                        $deduction = 0;
                        break;
                    }
                }
            }
            unset($ad);
        }

        $merged_history[$i]['remaining_extra'] = $running_extra_naya;
    }

    $total_extra_naya_remaining = $running_extra_naya;

    // --- UI DISPLAY SORTING ---
    usort($merged_history, function($a, $b) {
        if ($a['timestamp'] == $b['timestamp']) {
            if ($a['priority'] == $b['priority']) { return $b['db_id'] - $a['db_id']; }
            return $b['priority'] - $a['priority'];
        }
        return $b['timestamp'] - $a['timestamp'];
    });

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
        
        .row-paid { color: #9ca3af !important; background-color: #fcfcfc; }
        .row-paid td { color: #9ca3af !important; text-decoration: line-through; }
        
        .debt-settled { color: #a1a1aa !important; background-color: #fafafa; text-decoration: line-through; }
        .debt-settled td { text-decoration: line-through; color: #a1a1aa !important; }
        .debt-settled td .no-strike { text-decoration: none !important; display: inline-block; }
        
        .strike-checkbox { text-decoration: line-through !important; opacity: 0.5; }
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
                                    <th class="text-center w-12">Settle</th>
                                    <th>Date</th>
                                    <th>Ref / Bill</th>
                                    <th>Load No</th>
                                    <th>Description / Reason</th>
                                    <th class="text-right">Total Value</th>
                                    <th class="text-right">Net Received</th>
                                    <th class="text-right text-orange-600 bg-orange-50/20">Load Debt (පරණ ණය)</th>
                                    <th class="text-right text-purple-600 bg-purple-50/20">Given / Cut Naya</th>
                                    <th class="text-right text-green-600 bg-green-50/20">Remaining Extra Naya</th>
                                    <th class="text-center">Status</th>
                                </tr>
                            </thead>
                            <tbody class="text-xs font-semibold text-gray-700">
                                <?php foreach($merged_history as $item): 
                                    $is_paid = (strcasecmp($item['status'], 'paid') === 0);
                                    
                                    $row_class = '';
                                    if ($is_paid) {
                                        $row_class = 'row-paid';
                                    } elseif ($item['is_settled']) {
                                        $row_class = 'debt-settled';
                                    }
                                ?>
                                    <tr class="hover:bg-gray-50 <?php echo $row_class; ?>">
                                        <td class="text-center">
                                            <?php if($item['type'] == 'Debt'): ?>
                                                <span class="no-strike">
                                                    <input type="checkbox" 
                                                           onclick="toggleSettle(this, <?php echo $item['id']; ?>)" 
                                                           <?php echo $item['is_settled'] ? 'checked' : ''; ?> 
                                                           class="w-4 h-4 rounded border-gray-300 text-green-600 focus:ring-green-500 <?php echo $item['is_settled'] ? 'strike-checkbox' : ''; ?>">
                                                </span>
                                            <?php else: ?>
                                                <span class="text-gray-300">-</span>
                                            <?php endif; ?>
                                        </td>
                                        
                                        <td class="font-bold"><?php echo $item['date']; ?></td>
                                        <td class="font-bold"><?php echo $item['ref']; ?></td>
                                        <td class="font-bold text-blue-600"><?php echo $item['load_no']; ?></td>
                                        <td class="text-gray-500 text-[11px]"><?php echo $item['description']; ?></td>
                                        
                                        <td class="text-right"><?php echo $item['total_value'] > 0 ? "Rs. ".number_format($item['total_value'],2) : '-'; ?></td>
                                        <td class="text-right text-green-600"><?php echo $item['received_amount'] > 0 ? "Rs. ".number_format($item['received_amount'],2) : '-'; ?></td>
                                        
                                        <td class="text-right font-bold text-orange-600 bg-orange-50/10">
                                            <?php echo $item['load_debt'] > 0 ? "Rs. ".number_format($item['load_debt'],2) : '-'; ?>
                                        </td>
                                        
                                        <td class="text-right font-bold bg-purple-50/10">
                                            <?php 
                                                if($item['type'] == 'Debt') {
                                                    echo "<span class='text-purple-600'>Rs. ".number_format($item['given_extra'],2)."</span>";
                                                } elseif($item['extra_naya_deduction'] > 0) {
                                                    echo "<span class='text-red-500'>-Rs. ".number_format($item['extra_naya_deduction'],2)."</span>";
                                                } else {
                                                    echo '-';
                                                }
                                            ?>
                                        </td>

                                        <td class="text-right font-black text-green-600 bg-green-50/10">
                                            <span class="no-strike">
                                                <?php echo "Rs. ".number_format($item['remaining_extra'],2); ?>
                                            </span>
                                        </td>

                                        <td class="text-center">
                                            <span class="no-strike">
                                                <?php if($is_paid): ?>
                                                    <span class="px-2 py-0.5 text-[9px] font-black bg-green-100 text-green-800 rounded-full">PAID</span>
                                                <?php elseif($item['is_settled']): ?>
                                                    <span class="px-2 py-0.5 text-[9px] font-black bg-gray-200 text-gray-600 rounded-full">SETTLED</span>
                                                <?php elseif(strcasecmp($item['status'], 'pending') === 0): ?>
                                                    <span class="px-2 py-0.5 text-[9px] font-black bg-amber-100 text-amber-800 rounded-full">PENDING</span>
                                                <?php else: ?>
                                                    <span class="text-gray-400">-</span>
                                                <?php endif; ?>
                                            </span>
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

        // --- AJAX FUNCTION TO UPDATE SETTLED STATUS WITH CONFIRMATION & TOAST ALERTS ---
        function toggleSettle(checkbox, advanceId) {
            const isChecked = checkbox.checked ? 1 : 0;
            
            // Confirm Alert Message (සිංහලෙන්)
            const confirmMessage = isChecked 
                ? "ඔබ මෙම ණය පේළිය සම්පූර්ණයෙන්ම පියවා ඇති (Settled) බවට සලකුණු කිරීමට වග බලා ගත්තාද?" 
                : "මෙම ණය පේළිය නැවත හිඟ ණය (Pending) ගණයට පත් කිරීමට ඔබට අවශ්‍යද?";
                
            if (!confirm(confirmMessage)) {
                checkbox.checked = !checkbox.checked; // Cancel කළහොත් ආපසු තිබූ තත්ත්වයට පත් කරයි
                return;
            }
            
            const formData = new FormData();
            formData.append('action', 'toggle_settle');
            formData.append('advance_id', advanceId);
            formData.append('is_settled', isChecked);

            fetch(window.location.href, {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if(data.success) {
                    showNotification(isChecked ? 'ණය පේළිය සාර්ථකව පියවන ලදී! (Settled)' : 'ණය පේළිය නැවත හිඟ ණය ගණයට පත් කරන ලදී!', 'success');
                    setTimeout(() => {
                        window.location.reload();
                    }, 1200);
                } else {
                    showNotification('තත්ත්වය වෙනස් කිරීමට නොහැකි විය. නැවත උත්සාහ කරන්න.', 'error');
                    checkbox.checked = !checkbox.checked; 
                }
            })
            .catch(error => {
                console.error('Error:', error);
                showNotification('ජාල සම්බන්ධතා දෝෂයකි!', 'error');
                checkbox.checked = !checkbox.checked;
            });
        }

        // --- FLOATING NOTIFICATION COMPONENT ---
        function showNotification(message, type) {
            const oldAlert = document.getElementById('floating-alert');
            if (oldAlert) { oldAlert.remove(); }

            const alertDiv = document.createElement('div');
            alertDiv.id = 'floating-alert';
            alertDiv.className = `fixed bottom-5 right-5 px-6 py-4 rounded-2xl shadow-2xl text-white font-bold text-sm z-50 transform transition-all duration-300 flex items-center gap-3 border-2`;
            
            if (type === 'success') {
                alertDiv.className += ' bg-emerald-600 border-emerald-400';
                alertDiv.innerHTML = `<i data-lucide="check-circle" class="w-5 h-5 text-white"></i> <span>${message}</span>`;
            } else {
                alertDiv.className += ' bg-rose-600 border-rose-400';
                alertDiv.innerHTML = `<i data-lucide="alert-triangle" class="w-5 h-5 text-white"></i> <span>${message}</span>`;
            }

            document.body.appendChild(alertDiv);
            lucide.createIcons();

            setTimeout(() => {
                alertDiv.style.opacity = '0';
                setTimeout(() => alertDiv.remove(), 300);
            }, 2500);
        }
    </script>
</body>
</html>