<?php

declare(strict_types=1);

// A page whose policy forbids each script. Its own script writes `ran` only when the policy is
// bypassed; without `?inner`, it holds itself again from another site. With `?report`, the policy only
// reports each style of the page.
header(isset($_GET['report']) ? "Content-Security-Policy-Report-Only: style-src 'self'" : "Content-Security-Policy: script-src 'none'");
$inner = isset($_GET['inner']);
$port = filter_var($_SERVER['SERVER_PORT'] ?? null, FILTER_VALIDATE_INT);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Policy</title>
</head>
<body>
<p id="state">blocked</p>
<script>document.getElementById('state').textContent = 'ran';</script>
<?php if (! $inner) { ?>
<iframe id="cross" src="http://localhost:<?= $port ?>/csp.php?inner=1"></iframe>
<?php } ?>
</body>
</html>
