<?php

// Low warning threshold (FR-8.18), shared by the printer page and Quick Settings.

?>
        <div class="bp-line" data-bp="threshold">Warnung „fast leer“ ab 3 (Papier und Farbe)</div>
        <div class="bp-actions" data-bp="threshold-buttons">
            <button type="button" class="bp-btn" data-bp="threshold-change">Ändern</button>
        </div>
        <form class="bp-entry" data-bp="threshold-entry" novalidate hidden>
            <label for="bp-threshold-value">Warnung „fast leer“ ab (2 bis 60)</label>
            <input id="bp-threshold-value" data-bp="threshold-value" type="number" inputmode="numeric" min="2" max="60" step="1">
            <div class="bp-line bp-line--warn" data-bp="threshold-invalid" hidden>Ungültiger Wert – bitte 2 bis 60 eingeben</div>
            <div class="bp-actions">
                <button type="submit" class="bp-btn bp-btn--ok" data-bp="threshold-save">Speichern</button>
                <button type="button" class="bp-btn" data-bp="threshold-cancel">Abbrechen</button>
            </div>
        </form>
