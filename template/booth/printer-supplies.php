<?php

// Printer card (FSD §12b), shared by the printer page and Quick Settings: paper and ink counts.

?>
    <section class="bp-card" data-bp="supplies" data-tab="drucker">
        <h2>Papier und Farbe</h2>
        <div class="bp-count" data-bp="paper">Papier: unbekannt</div>
        <div class="bp-count" data-bp="prints">Farbkassette: unbekannt</div>
        <div class="bp-warn" data-bp="supply-warnings" hidden></div>
        <div class="bp-actions" data-bp="supply-buttons">
            <button type="button" class="bp-btn" data-supply="paper">Papier nachgefüllt</button>
            <button type="button" class="bp-btn" data-supply="prints">Farbkassette gewechselt</button>
        </div>
        <form class="bp-entry" data-bp="entry" hidden>
            <label for="bp-entry-value" data-bp="entry-label"></label>
            <input id="bp-entry-value" data-bp="entry-value" type="number" inputmode="numeric" min="0" max="999" step="1" required>
            <div class="bp-actions">
                <button type="submit" class="bp-btn bp-btn--ok" data-bp="entry-save">Speichern</button>
                <button type="button" class="bp-btn" data-bp="entry-cancel">Abbrechen</button>
            </div>
        </form>
    </section>
