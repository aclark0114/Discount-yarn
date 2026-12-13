<?php
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/activity.php';

$store = (string)config('store_name');
$support = (string)config('support_email');
$reddit = reddit_enabled();

page_header('Privacy', 'What ' . $store . ' collects when you shop, and what it is used for.', '', url('privacy.php'));
?>
<div class="wrap section narrow prose">
  <h1>Privacy</h1>
  <p>This page explains, in plain words, what we collect when you visit or shop and what we do with it.</p>

  <h2>When you order</h2>
  <p>Checkout is handled by Stripe. We keep your name, email address and shipping address, plus what you ordered, so we can ship your yarn and email you about your order. Your card details go straight to Stripe and never touch our server.</p>

  <h2>Our email list</h2>
  <p>If you sign up, we keep your email address (and first name, if you give it) to send news about new yarn and price drops. You confirm your address before anything is sent, and every email has a link to unsubscribe.</p>

  <h2>Contact form</h2>
  <p>A message you send through our contact page comes to our inbox by email, with your name and email address, so we can reply. You get a copy for your records.</p>

  <h2>Visit stats</h2>
  <p>We count page views, adds to cart and checkouts on our own server to see what shoppers like. We don't store IP addresses. A visitor is an anonymous ID that changes every day, and a rough location (country, state, city) is worked out from the IP address when you arrive, then the IP address is thrown away. These stats are deleted after <?= ACTIVITY_KEEP_DAYS ?> days. Page views from browsers with Do Not Track turned on are not counted.</p>
  <p>While you shop, the store keeps an anonymous copy of what is in your cart (products and quantities, with no name, email or IP address) so we can see which products people are interested in. It is deleted after <?= LIVE_CART_KEEP_DAYS ?> days.</p>
  <p>The store uses one cookie of its own, a session cookie that holds your cart while you shop. It is removed when you close your browser.</p>

  <?php if ($reddit): ?>
  <h2>Reddit ads</h2>
  <p>We advertise on Reddit. To see which ads lead to sales, our pages load the Reddit Pixel, which sets a Reddit cookie in your browser. We tell Reddit when you view pages and products, search, add to cart, sign up for our list, send us a message, or buy. For a purchase we also send the order number, the amount, what you bought and your email address in scrambled (hashed) form, so Reddit can match the sale to an ad without reading the address. If you came from a Reddit ad, we pass along the click code Reddit added to the link.</p>
  <p>Reddit uses this under its own privacy policy. If your browser sends Do Not Track or Global Privacy Control, none of this happens: the pixel isn't loaded and your order isn't reported to Reddit.</p>
  <?php endif; ?>

  <h2>Sharing</h2>
  <p>We don't sell your information. We share it only with the services that run the store: Stripe for payments, Postmark for email<?= $reddit ? ', and Reddit for ad measurement as described above' : '' ?>.</p>

  <h2>Questions</h2>
  <p>To ask what we have about you, or to have it deleted, email <a href="mailto:<?= e($support) ?>"><?= e($support) ?></a>.</p>
</div>
<?php page_footer();
