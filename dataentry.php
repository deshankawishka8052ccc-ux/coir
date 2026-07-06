<?php
session_start();
// User ලොග් වෙලා නැත්නම් කෙලින්ම login.php පිටුවට හරවා යැවීම
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header("Location: login.php");
    exit;
}

// --- DATABASE CONNECTION CONFIGURATION ---
$host = "localhost";
$username = "root"; 
$password = "";     
$dbname = "sehansa_coir";

$conn = new mysqli($host, $username, $password, $dbname);
if ($conn->connect_error) { die("Database Connection Failed: " . $conn->connect_error); }

$message = "";
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['save_data'])) {
    $buyerName = strtoupper(trim($_POST['businessName']));
    $buyerID = trim($_POST['buyerID']);
    $supplierName = strtoupper(trim($_POST['supplierName']));
    $loadNumber = trim($_POST['loadNumber']);
    $receivedDate = $_POST['receivedDate'];
    $givenMoney = !empty($_POST['givenMoney']) ? $_POST['givenMoney'] : 0;
    $dueMoney = !empty($_POST['dueMoney']) ? $_POST['dueMoney'] : 0; 
    $loadPrice = !empty($_POST['loadPrice']) ? $_POST['loadPrice'] : 0; 

    // 💡 [UPDATE] Outside Load එකක් නම් සප්ලයර් නම හිස්ව එන්න පුළුවන් නිසා වැලිඩේෂන් එක වෙනස් කලා
    // සප්ලයර් නම හිස් නම් ඩේටාබේස් එකට '-' (ඉරක්) විදිහට යනවා (එතකොට සප්ලයර් ලිස්ට් එකට වැටෙන්නේ නැහැ)
    if (empty($supplierName)) {
        $supplierName = "-"; 
    }

    if (!empty($buyerName) && !empty($receivedDate)) {
        
        // 1. Buyer පරීක්ෂා කිරීම සහ ඇතුළත් කිරීම
        $checkBuyer = $conn->prepare("SELECT buyer_id FROM buyers WHERE buyer_name = ?");
        $checkBuyer->bind_param("s", $buyerName);
        $checkBuyer->execute();
        $result = $checkBuyer->get_result();

        if ($result->num_rows == 0) {
            $insertBuyer = $conn->prepare("INSERT INTO buyers (buyer_id, buyer_name) VALUES (?, ?)");
            $insertBuyer->bind_param("ss", $buyerID, $buyerName);
            $insertBuyer->execute();
            $insertBuyer->close();
        } else {
            $row = $result->fetch_assoc();
            $buyerID = $row['buyer_id'];
        }
        $checkBuyer->close();

        // 2. Transaction/Load එක සුරැකීම (load_price ද ඇතුළත්ව)
        $insertTx = $conn->prepare("INSERT INTO transactions (buyer_id, supplier_name, load_number, received_date, given_money, due_money, load_price) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $insertTx->bind_param("ssssddd", $buyerID, $supplierName, $loadNumber, $receivedDate, $givenMoney, $dueMoney, $loadPrice);
        
        if ($insertTx->execute()) {
            $message = "<div class='bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded mb-4 shadow-sm'>දත්ත සාර්ථකව Database එකට සුරැකුණා!</div>";
        } else {
            $message = "<div class='bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-4 shadow-sm'>දත්ත සුරැකීමේදී ගැටලුවක් ඇතිවිය: " . $conn->error . "</div>";
        }
        $insertTx->close();
    } else {
        $message = "<div class='bg-yellow-100 border border-yellow-400 text-yellow-700 px-4 py-3 rounded mb-4 shadow-sm'>කරුණාකර අනිවාර්යය විස්තර ඇතුළත් කරන්න.</div>";
    }
}

// FETCH DATA FOR JAVASCRIPT
$buyersArr = [];
$resTable = $conn->query("SELECT buyer_id, buyer_name FROM buyers");
while($r = $resTable->fetch_assoc()) { $buyersArr[$r['buyer_name']] = $r['buyer_id']; }

$supplierCounters = [];
$resCounts = $conn->query("SELECT SUBSTRING(supplier_name, 1, 1) as letter, COUNT(*) as cnt FROM transactions WHERE supplier_name != '-' GROUP BY letter");
while($r = $resCounts->fetch_assoc()) { $supplierCounters[$r['letter']] = (int)$r['cnt']; }

$conn->close();
?>

<!DOCTYPE html>
<html lang="si">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sehansa Coir Management - Data Entry</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://unpkg.com/lucide@latest"></script>
    <style>
        body { font-family: 'Segoe UI', sans-serif; background-color: #f9f9f7; }
        .sidebar-expanded { width: 260px !important; }
        .nav-text { white-space: nowrap; opacity: 0; transition: opacity 0.2s; pointer-events: none; }
        .sidebar-expanded .nav-text { opacity: 1; pointer-events: auto; }
    </style>
</head>
<body class="flex min-h-screen">

    <aside id="sidebar" class="h-screen bg-[#5d4037] text-white w-20 fixed left-0 top-0 flex flex-col shadow-2xl transition-all duration-300 z-50 overflow-hidden">
        <div class="p-6 cursor-pointer flex items-center" onclick="toggleSidebar()">
            <i data-lucide="menu" class="w-8 h-8 text-green-400"></i>
            <span class="nav-text ml-4 font-black text-green-400 text-xl">SEHANSA</span>
        </div>
        <nav class="flex-1 px-3 mt-6 space-y-4">
            <div class="flex items-center p-3 bg-[#2e7d32] rounded-2xl cursor-pointer">
                <i data-lucide="layout-dashboard"></i>
                <span class="nav-text ml-4 font-bold">Data Entry Form</span>
            </div>
            <a href="reports.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition">
                <i data-lucide="file-spreadsheet"></i>
                <span class="nav-text ml-4">Reports & Records</span>
            </a>
            <a href="suppliers.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition">
               <i data-lucide="users"></i>
               <span class="nav-text ml-4">Supplier Advance</span>
            </a>
            <a href="buyer_advances.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition">
                <i data-lucide="hand-coins"></i>
                <span class="nav-text ml-4">Buyer Extra Naya</span>
            </a>
            <a href="buyer_details.php" class="flex items-center p-3 hover:bg-[#795548] rounded-2xl cursor-pointer transition">
               <i data-lucide="building-2"></i>
               <span class="nav-text ml-4">Buyer Details</span>
            </a>
            <a href="logout.php" onclick="return confirmLogout(event)" class="flex items-center p-3 hover:bg-red-700/80 rounded-2xl cursor-pointer transition text-red-200 hover:text-white mt-auto mb-4">
              <i data-lucide="log-out"></i>
              <span class="nav-text ml-4 font-bold">Log Out</span>
            </a>
        </nav>
    </aside>

    <main id="main-content" class="flex-1 ml-20 transition-all duration-300">
        <header class="bg-white border-b p-6 shadow-sm flex justify-between items-center">
            <h1 class="text-xl font-black text-[#5d4037] tracking-wide uppercase">SEHANSA COIR MANAGEMENT</h1>
        </header>

        <div class="p-6 md:p-10 max-w-5xl mx-auto">
            <?php echo $message; ?>

            <div class="bg-white shadow-lg rounded-[2rem] overflow-hidden border border-gray-100">
                <div class="bg-[#2e7d32] p-5 text-white font-bold flex justify-between items-center text-lg">
                    <div class="flex items-center gap-2">
                        <i data-lucide="plus-circle"></i> නව ගනුදෙනුවක් ඇතුළත් කිරීම
                    </div>
                    
                    <label class="flex items-center gap-2 bg-green-700 hover:bg-green-800 px-4 py-1.5 rounded-xl cursor-pointer transition text-sm select-none">
                        <input type="checkbox" id="outsideLoadToggle" onchange="toggleOutsideLoad()" class="w-4 h-4 accent-green-500 rounded cursor-pointer">
                        <span>Outside Load (පිටින් ආපු ලෝඩ් එකක්)</span>
                    </label>
                </div>
                
                <form method="POST" action="" id="transactionForm" class="p-6 md:p-8 grid grid-cols-1 md:grid-cols-2 gap-6">
                    <div>
                        <label class="block text-sm font-bold text-gray-600 mb-1">Business/Buyer Name</label>
                        <input list="buyer-list" id="businessName" name="businessName" oninput="handleBuyerInput()" class="w-full border-2 p-3 rounded-xl focus:ring-2 focus:ring-green-500 outline-none transition" placeholder="නම ටයිප් කරන්න..." required>
                        <datalist id="buyer-list"></datalist>
                    </div>
                    <div>
                        <label class="block text-sm font-bold text-gray-600 mb-1">Buyer ID</label>
                        <input type="text" id="buyerID" name="buyerID" readonly class="w-full border bg-gray-50 p-3 rounded-xl font-bold text-blue-700 outline-none" placeholder="Auto ID">
                    </div>
                    
                    <div class="md:col-span-2">
                        <label class="block text-sm font-bold text-gray-600 mb-1">Received Date</label>
                        <input type="date" id="receivedDate" name="receivedDate" class="w-full border-2 p-3 rounded-xl focus:ring-2 focus:ring-green-500 outline-none" required>
                    </div>

                    <div id="supplierFieldsSection" class="md:col-span-2 grid grid-cols-1 md:grid-cols-2 gap-6 transition-all duration-300">
                        <div>
                            <label class="block text-sm font-bold text-gray-600 mb-1">Supplier Name</label>
                            <input type="text" id="supplierName" name="supplierName" oninput="generateLoadNumber()" class="w-full border-2 p-3 rounded-xl focus:ring-2 focus:ring-green-500 outline-none transition" placeholder="සැපයුම්කරුගේ නම..." required>
                        </div>
                        <div>
                            <label class="block text-sm font-bold text-gray-600 mb-1">Load Number</label>
                            <input type="text" id="loadNumber" name="loadNumber" readonly class="w-full border bg-gray-50 p-3 rounded-xl font-bold text-green-700 outline-none">
                        </div>

                        <div>
                            <label class="block text-sm font-bold text-amber-700 mb-1">Load Price / ලෝඩ් එකේ මිල (LKR)</label>
                            <input type="number" id="loadPrice" name="loadPrice" min="0" step="0.01" class="w-full border-2 border-amber-200 bg-amber-50/20 p-3 rounded-xl focus:ring-2 focus:ring-amber-500 outline-none font-bold" placeholder="0.00" required>
                        </div>

                        <div>
                            <label class="block text-sm font-bold text-gray-600 mb-1">Buyer Given Money (LKR)</label>
                            <input type="number" id="givenMoney" name="givenMoney" min="0" step="0.01" class="w-full border-2 p-3 rounded-xl focus:ring-2 focus:ring-green-500 outline-none" placeholder="0.00">
                        </div>
                        <div class="md:col-span-2">
                            <label class="block text-sm font-bold text-red-600 mb-1">Buyer Due Money (LKR)</label>
                            <input type="number" id="dueMoney" name="dueMoney" min="0" step="0.01" class="w-full border border-red-200 bg-red-50/30 p-3 rounded-xl focus:ring-2 focus:ring-red-500 outline-none font-semibold text-red-700" placeholder="0.00">
                        </div>
                    </div>

                    <div class="md:col-span-2 mt-4">
                        <button type="submit" name="save_data" class="w-full bg-[#2e7d32] hover:bg-[#1b5e20] text-white font-bold py-4 rounded-xl transition shadow-md hover:shadow-lg flex items-center justify-center gap-2">
                            <i data-lucide="save" class="w-5 h-5"></i> දත්ත සුරකින්න (Save Data)
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </main>

    <script>
        lucide.createIcons();
        let buyerDatabase = <?php echo json_encode($buyersArr); ?>; 
        let supplierHistory = <?php echo json_encode($supplierCounters); ?>;

        window.onload = function() {
            updateBuyerDropdown();
            document.getElementById('receivedDate').valueAsDate = new Date();
        };

        function toggleSidebar() {
            const sb = document.getElementById('sidebar');
            const mc = document.getElementById('main-content');
            sb.classList.toggle('sidebar-expanded');
            mc.style.marginLeft = sb.classList.contains('sidebar-expanded') ? "260px" : "80px";
        }

        function handleBuyerInput() {
            const nameInput = document.getElementById('businessName');
            const idInput = document.getElementById('buyerID');
            let name = nameInput.value.trim().toUpperCase();

            if (buyerDatabase[name]) {
                idInput.value = buyerDatabase[name];
            } else if (name.length > 0) {
                let nextID = "B-" + (Object.keys(buyerDatabase).length + 1).toString().padStart(3, '0');
                idInput.value = nextID;
            } else {
                idInput.value = "";
            }
        }

        function updateBuyerDropdown() {
            const list = document.getElementById('buyer-list');
            list.innerHTML = "";
            Object.keys(buyerDatabase).forEach(name => {
                let option = document.createElement('option');
                option.value = name;
                list.appendChild(option);
            });
        }

        function generateLoadNumber() {
            if(document.getElementById('outsideLoadToggle').checked) return;

            const name = document.getElementById('supplierName').value.trim().toUpperCase();
            const loadInput = document.getElementById('loadNumber');
            if (name.length > 0) {
                let firstLetter = name.charAt(0);
                let count = (supplierHistory[firstLetter] || 0) + 1;
                loadInput.value = firstLetter + count.toString().padStart(3, '0');
            } else { loadInput.value = ''; }
        }

        function toggleOutsideLoad() {
            const isChecked = document.getElementById('outsideLoadToggle').checked;
            const supplierSection = document.getElementById('supplierFieldsSection');
            
            const sName = document.getElementById('supplierName');
            const lNum = document.getElementById('loadNumber');
            const lPrice = document.getElementById('loadPrice');
            const gMoney = document.getElementById('givenMoney');
            const dMoney = document.getElementById('dueMoney');

            if(isChecked) {
                sName.value = ""; 
                lNum.value = "0";
                lPrice.value = "0";
                gMoney.value = "0";
                dMoney.value = "0";

                sName.removeAttribute('required');
                lPrice.removeAttribute('required');

                supplierSection.classList.add('hidden');
            } else {
                sName.value = "";
                lNum.value = "";
                lPrice.value = "";
                gMoney.value = "";
                dMoney.value = "";

                sName.setAttribute('required', '');
                lPrice.setAttribute('required', '');

                supplierSection.classList.remove('hidden');
            }
        }

        function confirmLogout(event) {
            event.preventDefault(); 
            let response = confirm("ඔබට විශ්වාසද පද්ධතියෙන් ඉවත් වීමට අවශ්‍ය බව?");
            if (response) {
                window.location.href = "logout.php";
            }
        }
    </script>
</body>
</html>