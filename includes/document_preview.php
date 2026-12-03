<?php

function document_preview_link(string $url, string $label, bool $isPdf = false): void
{
    ?>
    <a class="document-preview-link" href="<?= h($url) ?>" target="_blank" rel="noopener noreferrer"
       data-preview-title="<?= h($label) ?>" data-preview-type="<?= $isPdf ? 'pdf' : 'image' ?>"
       aria-label="Preview <?= h($label) ?>" aria-haspopup="dialog" aria-controls="documentPreviewDialog">
        <?php if ($isPdf): ?><span aria-hidden="true">PDF</span>
        <?php else: ?><img src="<?= h($url) ?>" alt="" loading="lazy" referrerpolicy="no-referrer">
        <?php endif; ?>
    </a>
    <?php
}

function document_preview_upload(string $name, string $label, string $accept, int $maxMb, string $savedUrl = '', string $hint = '', bool $multiple = false): void
{
    ?>
    <div class="document-upload" data-document-upload data-max-bytes="<?= $maxMb * 1024 * 1024 ?>" data-document-label="<?= h($label) ?>">
        <label><?= h($label) ?>
            <input type="file" name="<?= h($name) ?>" accept="<?= h($accept) ?>"<?= $multiple ? ' multiple' : '' ?>>
            <?php if ($hint !== ''): ?><span class="form-note"><?= h($hint) ?></span><?php endif; ?>
        </label>
        <div class="document-preview-items" data-document-items<?= $savedUrl === '' ? ' hidden' : '' ?>>
            <?php if ($savedUrl !== '') document_preview_link($savedUrl, $label); ?>
        </div>
        <p class="document-preview-error" data-document-error role="status" hidden></p>
    </div>
    <?php
}

function document_preview_dialog(): void
{
    ?>
    <dialog class="document-preview-dialog" id="documentPreviewDialog" aria-labelledby="documentPreviewTitle">
        <header class="document-preview-header">
            <h2 id="documentPreviewTitle">Document preview</h2>
            <button class="document-preview-close" type="button" aria-label="Close document preview" autofocus>&times;</button>
        </header>
        <div class="document-preview-body">
            <img alt="" referrerpolicy="no-referrer" hidden>
            <iframe title="PDF preview" referrerpolicy="no-referrer" hidden></iframe>
            <p role="status" hidden>Preview unavailable.</p>
        </div>
        <footer class="document-preview-footer" hidden><a target="_blank" rel="noopener noreferrer">Open PDF</a></footer>
    </dialog>
    <?php
}
