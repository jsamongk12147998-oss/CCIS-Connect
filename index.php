<?php require 'inc/bootstrap.php';
$u = me();
go($u ? ($u['role'] === 'admin' ? '/admin/dashboard.php' : '/feed.php') : '/auth/login.php');
