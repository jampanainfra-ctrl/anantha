<style>
#siteFooter{background:#10241f;color:#e4dac3;padding:42px 0 0;font-family:'Inter',sans-serif}
#siteFooter a{text-decoration:none}
#siteFooter .public-footer__inner{width:min(1180px,calc(100% - 36px));margin:auto}
#siteFooter .public-footer__row{display:grid;grid-template-columns:1.2fr repeat(3,1fr);gap:24px;align-items:start}
#siteFooter .public-footer__brand{display:block;width:150px;max-width:100%;height:auto}
#siteFooter .public-footer__col strong{display:block;color:#f1cf8f;margin-bottom:8px}
#siteFooter .public-footer__col a,#siteFooter .public-footer__text{display:block;margin:8px 0 0;color:rgba(228,218,195,.76);line-height:1.6}
#siteFooter .public-footer__facts{display:grid;gap:7px;margin-top:10px;color:rgba(228,218,195,.76);line-height:1.5}
#siteFooter .public-footer__facts span{display:flex;align-items:center;gap:8px}
#siteFooter .public-footer__facts span:before{content:"";width:6px;height:6px;border-radius:50%;background:#f1cf8f}
#siteFooter .public-footer__col a:hover{color:#f1cf8f}
#siteFooter .public-footer__credit{margin-top:34px;border-top:1px solid rgba(228,218,195,.14);padding:18px 0;text-align:center;color:rgba(228,218,195,.68);font-size:.86rem}
@media(max-width:920px){#siteFooter .public-footer__row{grid-template-columns:1fr}}
@media(max-width:540px){#siteFooter .public-footer__inner{width:min(100% - 26px,1180px)}}
</style>
<footer id="siteFooter">
  <div class="public-footer__inner">
    <div class="public-footer__row">
      <div class="public-footer__col">
        <img class="public-footer__brand" src="<?php echo h(app_url('assets/anantha-logo.png')); ?>" width="640" height="366" alt="Anantha Event Lawns" loading="lazy" decoding="async">
        <span class="public-footer__text">DRK Raju Township, Plot 61, Kommadi Rd, Gandhi Nagar, Madhurawada, Andhra Pradesh 530045, India</span>
      </div>
      <div class="public-footer__col">
        <strong>Visit</strong>
        <a href="<?php echo h(app_url('index.php', '')); ?>#top">Home</a>
        <a href="<?php echo h(app_url('gallery.php', '')); ?>">Gallery</a>
        <a href="<?php echo h(app_url('blogs.php', '')); ?>">Blogs</a>
        <a href="<?php echo h(app_url('rules.php', '')); ?>">Venue rules</a>
        <a href="<?php echo h(app_url('index.php', '')); ?>#visit">Contact</a>
      </div>
      <div class="public-footer__col">
        <strong>Reach us</strong>
        <a href="tel:+917995011199">+91 79950 11199</a>
        <a href="mailto:<?php echo h(CONTACT_EMAIL); ?>"><?php echo h(CONTACT_EMAIL); ?></a>
        <a href="https://instagram.com/ananthaeventlawns" target="_blank" rel="noopener">@ananthaeventlawns</a>
      </div>
      <div class="public-footer__col">
        <strong>Ceremony</strong>
        <div class="public-footer__facts">
          <span>One event per day</span>
          <span>Up to 300 guests</span>
          <span>Private quotation</span>
        </div>
        <span class="public-footer__text">&copy; <?php echo date('Y'); ?> Anantha Event Lawns</span>
      </div>
    </div>
    <div class="public-footer__credit">
      <?php include __DIR__ . '/manacoding_credit.php'; ?>
    </div>
  </div>
</footer>
