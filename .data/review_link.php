<?php
/**
 * The review link an order's email carries, for test_reviews.py.
 *
 *     php .data/review_link.php REFERENCE product-slug
 *
 * The suite cannot read the email, so it asks the code that writes it. Every
 * check that matters — that a tampered link opens nothing, that one link
 * cannot be used for another order or product — is made against the server
 * with this link as the starting point, not here.
 */
declare(strict_types=1);
require __DIR__ . '/../inc/config.php';
echo review_link((string) ($argv[1] ?? ''), (string) ($argv[2] ?? '')), "\n";
