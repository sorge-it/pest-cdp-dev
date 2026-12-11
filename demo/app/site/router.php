<?php

declare(strict_types=1);

// A small shop for the demo, served by `php -S`: a list of products, and a page for each with a
// cart button.

const PRODUCTS = [
    'coffee' => 'Coffee', 'tea' => 'Tea', 'cocoa' => 'Cocoa', 'juice' => 'Juice', 'water' => 'Water',
    'bread' => 'Bread', 'cheese' => 'Cheese', 'honey' => 'Honey', 'apples' => 'Apples', 'pears' => 'Pears',
];

$path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($path === '/') {
    $items = '';

    foreach (PRODUCTS as $slug => $name) {
        $items .= sprintf('<li><a href="/product/%s">%s</a></li>', $slug, $name);
    }

    page('Products', '<h1>Products</h1><ul>'.$items.'</ul>');
} elseif (preg_match('#^/product/([a-z]+)$#', $path, $match) === 1 && isset(PRODUCTS[$match[1]])) {
    page(PRODUCTS[$match[1]], sprintf(
        '<h1>%s</h1><button id="add">Add to cart</button><p id="cart">0 in cart</p>'
        .'<script>let count = 0; document.getElementById("add").addEventListener("click", () => {'
        .'document.getElementById("cart").textContent = ++count + " in cart"; });</script>',
        PRODUCTS[$match[1]],
    ));
} else {
    http_response_code(404);
    page('Not found', '<h1>Not found</h1>');
}

function page(string $title, string $body): void
{
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>', $title, '</title></head><body>', $body, '</body></html>';
}
