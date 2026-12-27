<?php
declare(strict_types=1);

if ($_SERVER['REQUEST_URI'] === '/missing') {
    http_response_code(404);
    return;
}

$visited = isset($_COOKIE['visited']);
setcookie('visited', '1', ['httponly' => true]);
?>
<!doctype html>
<html lang="en">
<head><title>Browser testing fixture</title></head>
<body>
<p><?= $visited ? 'Returning' : 'Fresh' ?></p>
<label for="value">Value</label>
<input id="value">
<button id="submit" type="button">Save</button>
<p id="result" hidden></p>
<p hidden>Hidden text</p>
<script>
document.querySelector('#submit').addEventListener('click', () => {
  setTimeout(() => {
    const result = document.querySelector('#result');
    result.textContent = `Saved: ${document.querySelector('#value').value}`;
    result.hidden = false;
  }, 150);
});
</script>
</body>
</html>
