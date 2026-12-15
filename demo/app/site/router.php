<?php

declare(strict_types=1);

// A small shop for the demo, served by `php -S`: a list of products, a page for each with a cart
// button, a checkout that reads the product from the cookie `cart`, and the page of the order.

const PRODUCTS = [
    'coffee' => 'Coffee', 'tea' => 'Tea', 'cocoa' => 'Cocoa', 'juice' => 'Juice', 'water' => 'Water',
    'bread' => 'Bread', 'cheese' => 'Cheese', 'honey' => 'Honey', 'apples' => 'Apples', 'pears' => 'Pears',
];

$path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
$cart = PRODUCTS[(string) ($_COOKIE['cart'] ?? '')] ?? null;

if ($path === '/') {
    $items = '';

    foreach (PRODUCTS as $slug => $name) {
        $items .= sprintf('<li><a href="/product/%s">%s</a></li>', $slug, $name);
    }

    page('Products', '<h1>Products</h1><ul>'.$items.'</ul>');
} elseif (preg_match('#^/product/([a-z]+)$#', $path, $match) === 1 && isset(PRODUCTS[$match[1]])) {
    page(PRODUCTS[$match[1]], sprintf(
        '<h1>%s</h1><button id="add">Add to cart</button><p id="cart">0 in cart</p>'
        .'<label for="count">Quantity</label> <input id="count" value="0" readonly>'
        .'<script>let count = 0; document.getElementById("add").addEventListener("click", () => {'
        .'document.getElementById("cart").textContent = ++count + " in cart";'
        .'document.getElementById("count").value = count; });</script>',
        PRODUCTS[$match[1]],
    ));
} elseif ($path === '/checkout' && $cart !== null) {
    page('Checkout', '<h1>Checkout</h1><p>Your cart: '.$cart.'</p><form method="post" action="/order">'
        .'<label for="name">Name</label> <input id="name" name="name">'
        .'<label for="quantity">Quantity</label> <input id="quantity" name="quantity" type="number" min="1" value="1">'
        .'<label for="shipping">Shipping</label> <select id="shipping" name="shipping">'
        .'<option value="standard">Standard</option><option value="express">Express</option></select>'
        .'<fieldset><legend>Payment</legend>'
        .'<label><input type="radio" name="payment" value="card" checked> Card</label>'
        .'<label><input type="radio" name="payment" value="invoice"> Invoice</label></fieldset>'
        .'<label for="notes">Notes</label> <textarea id="notes" name="notes">Ring twice</textarea>'
        .'<label><input type="checkbox" id="terms" name="terms" required> I accept the terms</label>'
        .'<button type="submit" id="pay">Pay</button><p id="hint" hidden>No fees for any payment</p></form>'
        .'<script>document.getElementById("pay").addEventListener("mouseenter", () => {'
        .'document.getElementById("hint").hidden = false; });</script>');
} elseif ($path === '/order' && $cart !== null && $_SERVER['REQUEST_METHOD'] === 'POST') {
    page('Order', sprintf(
        '<h1>Thank you, %s</h1><p>%d × %s, %s shipping, paid by %s</p><p>Notes: %s</p>',
        htmlspecialchars((string) ($_POST['name'] ?? '')),
        (int) ($_POST['quantity'] ?? 0),
        $cart,
        htmlspecialchars((string) ($_POST['shipping'] ?? '')),
        htmlspecialchars((string) ($_POST['payment'] ?? '')),
        htmlspecialchars((string) ($_POST['notes'] ?? '')),
    ));
} else {
    http_response_code(404);
    page('Not found', '<h1>Not found</h1>');
}

function page(string $title, string $body): void
{
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>', $title, '</title></head><body>', $body, '</body></html>';
}
