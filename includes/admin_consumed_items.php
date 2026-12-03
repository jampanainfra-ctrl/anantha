<section class="payment-history-card" aria-labelledby="consumedItemsTitle">
  <div class="payment-history-heading">
    <div>
      <h3 id="consumedItemsTitle">Consumed items</h3>
      <?php if ($canAddBooking || $canEditBooking): ?>
        <p>Leave quantity blank to charge the entered price once.</p>
      <?php endif; ?>
    </div>
    <strong>Rs <?= h(number_format($consumedCents / 100, 2)) ?></strong>
  </div>
  <div class="payment-consumed-items">
    <?php foreach ($canAddBooking ? [null, ...$consumedItems] : $consumedItems as $consumedItem): ?>
      <?php $isNewItem = $consumedItem === null; ?>
      <?php if (!$isNewItem): ?>
        <div class="payment-consumed-row">
          <div class="payment-consumed-description">
            <div>
              <strong><?= h($consumedItem['penalty_title']) ?></strong>
              <?php if ($consumedItem['consumed_quantity'] !== null): ?>
                <small><?= (int) $consumedItem['consumed_quantity'] ?> × Rs <?= h(number_format((float) $consumedItem['consumed_unit_price'], 2)) ?></small>
              <?php endif; ?>
            </div>
            <strong>Rs <?= h(number_format((float) $consumedItem['amount'], 2)) ?></strong>
          </div>
      <?php endif; ?>
      <?php if ($isNewItem || $canEditBooking || $canRemoveConsumedItems): ?>
        <?php if (!$isNewItem): ?><details><summary>Manage item</summary><?php endif; ?>
        <?php if ($isNewItem || $canEditBooking): ?>
          <form class="payment-consumed-form" method="post" action="<?= h(app_url('actions.php', 'admin')) ?>">
            <input type="hidden" name="action" value="<?= $isNewItem ? 'add_consumed_item' : 'update_consumed_item' ?>">
            <input type="hidden" name="booking_id" value="<?= $bookingId ?>">
            <input type="hidden" name="csrf_token" value="<?= h(referral_csrf_token()) ?>">
            <input type="hidden" name="back" value="<?= h($consumedItemBack) ?>">
            <?php if (!$isNewItem): ?><input type="hidden" name="item_id" value="<?= (int) $consumedItem['id'] ?>"><?php endif; ?>
            <label>Item name
              <input name="item_name" maxlength="160" required value="<?= h($consumedItem['penalty_title'] ?? '') ?>" placeholder="e.g. Soft drink">
            </label>
            <label>Price per item (Rs)
              <input name="unit_price" type="number" inputmode="decimal" min="0.01" max="9999999999.99" step="0.01" required value="<?= h((string) ($consumedItem['consumed_unit_price'] ?? '')) ?>">
            </label>
            <label>Quantity (optional)
              <input name="quantity" type="number" inputmode="numeric" min="1" max="4294967295" step="1" value="<?= h((string) ($consumedItem['consumed_quantity'] ?? '')) ?>">
            </label>
            <button class="btn gold" type="submit"><?= $isNewItem ? 'Add item' : 'Save changes' ?></button>
          </form>
        <?php endif; ?>
        <?php if (!$isNewItem && $canRemoveConsumedItems): ?>
          <form method="post" action="<?= h(app_url('actions.php', 'admin')) ?>" onsubmit="return confirm('Remove this consumed item from the bill?');">
            <input type="hidden" name="action" value="delete_consumed_item">
            <input type="hidden" name="booking_id" value="<?= $bookingId ?>">
            <input type="hidden" name="item_id" value="<?= (int) $consumedItem['id'] ?>">
            <input type="hidden" name="csrf_token" value="<?= h(referral_csrf_token()) ?>">
            <input type="hidden" name="back" value="<?= h($consumedItemBack) ?>">
            <button class="btn red" type="submit">Remove item</button>
          </form>
        <?php endif; ?>
        <?php if (!$isNewItem): ?></details><?php endif; ?>
      <?php endif; ?>
      <?php if (!$isNewItem): ?></div><?php endif; ?>
    <?php endforeach; ?>
    <?php if (!$consumedItems): ?><p class="form-note">No consumed items recorded.</p><?php endif; ?>
  </div>
</section>
