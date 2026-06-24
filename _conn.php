<?php
    $host="localhost";
    $user="root";
    $password="";
    $dbname="u276201717_unnati_wires";
    date_default_timezone_set("Asia/Kolkata");
    
    $conn = new mysqli($host, $user, $password, $dbname)
    or die ('Could not connect to the database server' . mysqli_connect_error());    $conn->set_charset("utf8mb4");
    
    // Explicitly set names and collation to resolve illegal mix of collations between app and db
    $conn->set_charset("utf8mb4");
    $conn->query("SET NAMES 'utf8mb4' COLLATE 'utf8mb4_general_ci'");
    $conn->query("SET CHARACTER SET utf8mb4");
