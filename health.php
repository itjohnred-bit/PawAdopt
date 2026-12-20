<?php
/**
 * Lightweight health check endpoint for Render (render.yaml → healthCheckPath).
 * It verifies that PHP can serve requests without opening a session or database.
 */

header('Content-Type: application/json');
header('Cache-Control: no-store');
http_response_code(200);
echo json_encode(['status' => 'ok']);
