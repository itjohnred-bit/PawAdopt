<?php
http_response_code(500);
header('Content-Type: text/html; charset=UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Server error - PawAdopt</title>
</head>
<body>
    <main>
        <h1>Something went wrong</h1>
        <p>PawAdopt is temporarily unable to complete this request. Please try again later.</p>
        <a href="/index.php">Return to the homepage</a>
    </main>
</body>
</html>
