# InstaPay by Maestr for PHP

For PHP 8.2+ with cURL and JSON. After the alpha is available on Packagist, run `composer require maestr/checkout:0.1.0-alpha1`.

To test from a local checkout, add a Composer path repository pointing to this directory. Set the path repository’s `options.versions` entry for `maestr/checkout` to `0.1.0-alpha1` and require that version. Load your application’s Composer autoloader.

```php
$client = new Maestr\Checkout\Client(
    (string) getenv('MAESTR_API_KEY'),
    (string) getenv('MAESTR_WORKSPACE_ID'),
    'test'
);
$quote = $client->availability(12535);
```

Pass a server-authorized array to `createPayment`. Store the payment ID and reference, then send the customer to the hosted page. Use the raw body from `php://input`, timestamp, signature, separate endpoint secret and a trusted saved order for `confirmPayment`. Deduplicate the proof and update the order in one transaction. Never fulfill from a redirect.

Catch `Maestr\Checkout\MaestrException` for `reason`, HTTP `status` and `retryable`. Never log the request body, private checkout URL or credentials. [Integration guide](https://www.maestr.com/developers/instapay-api/)

## Support

For account questions, contact [support@maestr.com](mailto:support@maestr.com). Keep credentials, customer details and payment links out of public issues.
