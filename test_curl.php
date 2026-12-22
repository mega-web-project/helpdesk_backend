<?php
echo "PHP version: " . phpversion() . PHP_EOL;
$ch = curl_init('https://oauth2.googleapis.com/token');
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 10);
curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, 'test=1');
$r = curl_exec($ch);
echo "cURL error: " . curl_error($ch) . PHP_EOL;
echo "cURL errno: " . curl_errno($ch) . PHP_EOL;
echo "Response: " . substr($r, 0, 200) . PHP_EOL;
curl_close($ch);

