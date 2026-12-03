<?php foreach (['profile' => 'Profile photo', 'aadhaar' => 'Masked Aadhaar photo'] as $kind => $label): ?>
    <?php $savedUrl = in_array($kind, $documentKinds, true)
        ? app_url('employee-document.php', 'admin') . '?' . http_build_query(['id' => $employeeId, 'kind' => $kind])
        : ''; ?>
    <div class="employee-image-field">
        <?php document_preview_upload($kind . '_photo', $label, 'image/jpeg,image/png', 2, $savedUrl); ?>
        <?php if ($kind === 'aadhaar'): ?>
            <label class="employee-checkbox"><input type="checkbox" name="aadhaar_masked" value="1"> The uploaded photo shows only the last four digits.</label>
        <?php endif; ?>
        <?php if ($savedUrl !== ''): ?>
            <label class="employee-checkbox"><input type="checkbox" name="remove_<?= $kind ?>" value="1"> Remove saved photo</label>
        <?php endif; ?>
    </div>
<?php endforeach; ?>
