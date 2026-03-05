<?php
session_start();
include "db.php";

if (!isset($_SESSION['user'])) exit;

$user_id = $_SESSION['user']['id'];
$user_role = $_SESSION['user']['role'];

// 1. Send Message
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_msg'])) {
    $msg = $conn->real_escape_string($_POST['message']);
    $receiver_id = intval($_POST['receiver_id']); 
    $conn->query("INSERT INTO chats (sender_id, receiver_id, message) VALUES ($user_id, $receiver_id, '$msg')");
    exit;
}

// 2. Fetch Messages
if (isset($_GET['fetch_msg'])) {
    $target_id = intval($_GET['receiver_id']);
    
    // when opening any chat, mark incoming messages as read
    if ($user_role == 'user') {
        // user has a single support thread: mark all messages sent to them as read
        $conn->query("UPDATE chats SET is_read = 1 
                      WHERE receiver_id = $user_id 
                        AND is_read = 0");
    } else {
        // staff marks as read any messages coming from the selected client
        // whether they were sent directly to this staff member or to the general team (receiver_id = 0)
        $conn->query("UPDATE chats SET is_read = 1 
                      WHERE sender_id = $target_id 
                        AND is_read = 0 
                        AND (receiver_id = $user_id OR receiver_id = 0)");
    }
    
    if ($user_role == 'user') {
        // user should see any chat record where they are participant
        $sql = "SELECT chats.* FROM chats 
                WHERE chats.sender_id = $user_id 
                   OR chats.receiver_id = $user_id 
                ORDER BY created_at ASC";
    } else {
        // Staff sees messages between the selected User and ANY staff member
        $sql = "SELECT chats.* FROM chats 
                LEFT JOIN users AS senders ON chats.sender_id = senders.id
                LEFT JOIN users AS receivers ON chats.receiver_id = receivers.id
                WHERE (chats.sender_id = $target_id AND (receivers.role = 'staff' OR chats.receiver_id = 0))
                OR (chats.receiver_id = $target_id AND senders.role = 'staff')
                ORDER BY created_at ASC";
    }
    
    $res = $conn->query($sql);
    while ($row = $res->fetch_assoc()) {
        $class = ($row['sender_id'] == $user_id) ? 'sent' : 'received';
        echo "<div class='msg $class'>".htmlspecialchars($row['message'])."</div>";
    }
    exit;
}

// 3. Fetch User List (For Staff Side)
if (isset($_GET['fetch_users'])) {
        // Finds all users who have an existing chat history and show unread counts per user
        $sql = "SELECT DISTINCT users.id, users.name FROM users 
                        JOIN chats ON (users.id = chats.sender_id OR users.id = chats.receiver_id)
                        WHERE users.role = 'user'";
        $res = $conn->query($sql);
        while ($row = $res->fetch_assoc()) {
                $uid = intval($row['id']);
                // Unread messages FROM this user for current staff: messages where sender_id = uid and is_read=0 and receiver is this staff or team(0)
                if ($user_role === 'staff' || $user_role === 'admin') {
                        $cntRes = $conn->query("SELECT COUNT(*) AS cnt FROM chats WHERE sender_id = $uid AND is_read = 0 AND (receiver_id = $user_id OR receiver_id = 0)");
                        $unread = $cntRes ? intval($cntRes->fetch_assoc()['cnt']) : 0;
                } else {
                        $unread = 0;
                }
                                $badge = $unread > 0 ? "<span class='user-unread' title='$unread unread'>$unread</span>" : "";
                                // compact user item: name on left, unread badge on right
                                echo "<div class='user-item' id='user_{$uid}' onclick=\"selectUser({$uid}, '".addslashes($row['name'])."')\">\n" .
                                         "  <div class='user-left'> <i class='fas fa-user-circle'></i> <span class='user-name'>".htmlspecialchars($row['name'])."</span></div>\n" .
                                         "  <div class='user-right'> {$badge} </div>\n" .
                                         "</div>";
        }
    exit;
}

// 4. Provide unread message count for current user
if (isset($_GET['unread_count'])) {
    if ($user_role === 'staff' || $user_role === 'admin') {
        $msgCountRes = $conn->query("SELECT COUNT(*) AS cnt FROM chats WHERE (receiver_id = $user_id OR receiver_id = 0) AND is_read = 0");
    } else {
        // regular user should only count messages addressed to them (not team messages)
        $msgCountRes = $conn->query("SELECT COUNT(*) AS cnt FROM chats WHERE receiver_id = $user_id AND is_read = 0");
    }
    $cnt = $msgCountRes ? $msgCountRes->fetch_assoc()['cnt'] : 0;
    echo $cnt;
    exit;
}
?>