<?php
require_once __DIR__ . '/../src/bootstrap.php';

if (isset($_SESSION['user_id'])) {
    header('Location: mypage.php');
} else {
    header('Location: login.php');
}
exit;
