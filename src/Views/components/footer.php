<?php
declare(strict_types=1);
use Bulbula\Core\View;
?>
<footer class="b-footer">
  <div class="b-container">
    <div class="b-footer__grid">
      <!-- Brand Column -->
      <div class="b-footer__brand">
        <div style="display: flex; align-items: center; gap: 0.65rem;">
          <img src="<?= View::asset('img/brand/icon-192.png') ?>" alt="" width="40" height="40" style="background:#FFFFFF;border-radius:10px;padding:2px;">
          <span style="font-size: 1.15rem; font-weight: 800; color: #FFFFFF; letter-spacing: 0.04em; text-transform: uppercase;">
            Bulbula <span style="color: var(--orange-300);">Brokers</span>
          </span>
          </span>
        </div>
        <p>
          A broker listings marketplace for Bole Bulbula. Every listing is documented by our operations team together with the broker’s written authority to advertise it.
        </p>
      </div>

      <!-- Discovery Column -->
      <div class="b-footer__col">
        <h4>Explore</h4>
        <ul>
          <li><a href="/">Home</a></li>
          <li><a href="/search">Search listings</a></li>
          <li><a href="/categories">Categories</a></li>
          <li><a href="/areas">Areas</a></li>
          <li><a href="/nearby">Nearby listings</a></li>
        </ul>
      </div>

      <!-- Trust & Policies Column -->
      <div class="b-footer__col">
        <h4>Trust &amp; Governance</h4>
        <ul>
          <li><a href="/about">About Bulbula Brokers</a></li>
          <li><a href="/policies/verification">Listing verification</a></li>
          <li><a href="/policies/sponsorship">Sponsored placement policy</a></li>
          <li><a href="/policies/reviews">Review policy</a></li>
        </ul>
      </div>

      <!-- Account & Operations Column -->
      <div class="b-footer__col">
        <h4>Access</h4>
        <ul>
          <li><a href="/auth/login">Customer Sign In</a></li>
          <li><a href="/account/saved">Saved listings</a></li>
          <li><a href="/nearby?lat=8.9538&amp;lng=38.7892&amp;radius=3500">Nearby map</a></li>
          <li><a href="/staff" style="color: var(--orange-300); font-weight: 500;">Staff Console &rarr;</a></li>
        </ul>
      </div>
    </div>

    <div class="b-footer__bottom">
      <div>&copy; <?= date('Y') ?> Bulbula Brokers &middot; Bole Bulbula, Addis Ababa, Ethiopia</div>
      <div>Verified Local Discovery &middot; Organic Ranking Integrity</div>
    </div>
  </div>
</footer>
