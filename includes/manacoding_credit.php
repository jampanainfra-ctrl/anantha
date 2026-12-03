<?php
// Reusable Mana Coding attribution. Copy this file and the logo asset to another PHP app.
// Update the logo URL below if that app uses a different asset path.
$manaCodingLogoUrl = function_exists('app_url')
    ? app_url('assets/manacoding-logo-optimized.png', '')
    : 'assets/manacoding-logo-optimized.png';
?>
<style>
.mana-coding-credit{display:inline-flex;align-items:center;justify-content:center;gap:11px;flex-wrap:wrap;text-align:left;font-family:Inter,Arial,sans-serif}
.mana-coding-credit__label{color:rgba(228,218,195,.65);font-size:.72rem;font-weight:800;letter-spacing:.14em;text-transform:uppercase}
.mana-coding-credit__link{display:inline-flex;align-items:center;gap:9px;padding:7px 13px 7px 8px;border:1px solid rgba(241,207,143,.34);border-radius:999px;background:linear-gradient(135deg,rgba(241,207,143,.14),rgba(255,255,255,.035));box-shadow:0 10px 28px -24px rgba(241,207,143,.72);color:#f1cf8f;font-weight:800;letter-spacing:.02em;text-decoration:none;transition:background .2s ease,color .2s ease,border-color .2s ease,transform .2s ease,box-shadow .2s ease}
.mana-coding-credit__logo{width:42px;height:42px;padding:3px;border-radius:9px;background:#fff;box-shadow:0 0 0 1px rgba(241,207,143,.3);object-fit:contain}
.mana-coding-credit__copy{display:grid;gap:2px}
.mana-coding-credit__url{font-size:.7rem;font-weight:500;letter-spacing:.04em;opacity:.78}
.mana-coding-credit__arrow{width:7px;height:7px;border-top:2px solid currentColor;border-right:2px solid currentColor;transform:rotate(45deg);transition:transform .2s ease}
.mana-coding-credit__link:hover{transform:translateY(-2px);border-color:#f1cf8f;background:#f1cf8f;color:#10241f;box-shadow:0 14px 34px -22px rgba(241,207,143,.95)}
.mana-coding-credit__link:hover .mana-coding-credit__arrow{transform:translateX(2px) rotate(45deg)}
@media(max-width:540px){.mana-coding-credit{gap:8px}.mana-coding-credit__label{font-size:.64rem}.mana-coding-credit__logo{width:38px;height:38px}}
</style>
<div class="mana-coding-credit">
  <span class="mana-coding-credit__label">Digital presence by</span>
  <a class="mana-coding-credit__link" href="https://manacoding.com" target="_blank" rel="noopener noreferrer" aria-label="Mana Coding digital presence — manacoding.com">
    <img class="mana-coding-credit__logo" src="<?php echo htmlspecialchars($manaCodingLogoUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="Mana Coding logo" loading="lazy" decoding="async">
    <span class="mana-coding-credit__copy"><strong>Mana Coding</strong><small class="mana-coding-credit__url">manacoding.com</small></span>
    <span class="mana-coding-credit__arrow" aria-hidden="true"></span>
  </a>
</div>
