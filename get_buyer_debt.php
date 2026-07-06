<?php
$host = "localhost"; $username = "root"; $password = ""; $dbname = "sehansa_coir";
$conn = new mysqli($host, $username, $password, $dbname);

if(isset($_GET['buyer_id'])) {
    $buyer_id = $conn->real_escape_string($_GET['buyer_id']);
    
    // ලබාදුන් මුළු ණය එකතුව
    $q1 = $conn->query("SELECT SUM(amount) AS total_debt FROM buyer_advances WHERE buyer_id = '$buyer_id' AND type = 'Debt'");
    $r1 = $q1->fetch_assoc();
    $total_debt = $r1['total_debt'] ? floatval($r1['total_debt']) : 0;

    // දැනටමත් බිල්පත් වලින් කපා හැර ඇති මුළු එකතුව
    $q2 = $conn->query("SELECT SUM(amount) AS total_deducted FROM buyer_advances WHERE buyer_id = '$buyer_id' AND type = 'Deduction'");
    $r2 = $q2->fetch_assoc();
    $total_deducted = $r2['total_deducted'] ? floatval($r2['total_deducted']) : 0;

    // ඉතිරි ණය ප්‍රමාණය
    $current_balance = $total_debt - $total_deducted;

    echo json_encode(['current_balance' => $current_balance]);
}
$conn->close();
?>