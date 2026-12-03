<link rel="stylesheet" href="<?php echo h(app_url('assets/pin-area-picker.css')); ?>">
<dialog class="pin-area-picker" id="pinAreaPicker" aria-labelledby="pinAreaTitle" aria-describedby="pinAreaBadge pinAreaDescription pinAreaRegion">
  <div class="pin-area-header">
    <button type="button" class="pin-area-close" id="pinAreaClose" aria-label="Close area picker">
      <span aria-hidden="true">&times;</span>
    </button>
    <span class="pin-area-badge" id="pinAreaBadge"><span class="pin-area-marker" aria-hidden="true"></span>PIN <strong id="pinAreaNumber"></strong></span>
    <h2 id="pinAreaTitle">Choose your area</h2>
    <p id="pinAreaDescription">Select the locality that matches your address.</p>
    <p class="pin-area-region" id="pinAreaRegion" hidden></p>
  </div>
  <ul class="pin-area-options" id="pinAreaOptions"></ul>
  <div class="pin-area-footer">
    <button type="button" class="pin-area-manual" id="pinAreaManual">Enter area manually</button>
  </div>
</dialog>
<script src="<?php echo h(app_url('assets/pin-area-picker.js')); ?>" defer></script>
