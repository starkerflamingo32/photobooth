<?php

// Printer cards (FSD §12b), shared by the printer page and Quick Settings: current print, decisions, "Blatt verbraucht?".

?>
    <section class="bp-card" data-bp="current" data-tab="drucker">
        <div class="bp-stage" data-bp="stage">…</div>
        <div class="bp-copies" data-bp="copies" hidden></div>
        <div class="bp-raw" data-bp="raw" hidden></div>
        <div class="bp-hint" data-bp="hint" hidden></div>
        <div class="bp-line" data-bp="queue" hidden>Druckwarteschlange angehalten</div>
        <div class="bp-actions" data-bp="release" hidden>
            <button type="button" class="bp-btn" data-bp="release-btn">Warteschlange freigeben</button>
        </div>
        <div class="bp-confirm" data-bp="release-confirm" hidden>
            <p>Warteschlange freigeben? Aufträge, die noch in der Warteschlange stehen, werden gelöscht.</p>
            <div class="bp-actions">
                <button type="button" class="bp-btn bp-btn--ok" data-bp="release-yes">Bestätigen</button>
                <button type="button" class="bp-btn" data-bp="release-no">Abbrechen</button>
            </div>
        </div>
        <div class="bp-line" data-bp="query" hidden></div>
        <div class="bp-line bp-muted" data-bp="message" hidden></div>
        <div class="bp-banner" data-bp="decided" hidden></div>
    </section>

    <section class="bp-card" data-bp="decide" hidden>
        <div class="bp-actions" data-bp="choices">
            <button type="button" class="bp-btn bp-btn--ok" data-choice="foto-da">Foto ist da</button>
            <button type="button" class="bp-btn bp-btn--warn" data-choice="foto-fehlt">Foto fehlt</button>
            <button type="button" class="bp-btn bp-btn--warn" data-choice="behoben">Behoben – nochmal drucken</button>
        </div>
        <div class="bp-confirm" data-bp="confirm" hidden>
            <p data-bp="confirm-text"></p>
            <div class="bp-actions">
                <button type="button" class="bp-btn bp-btn--ok" data-bp="confirm-yes"></button>
                <button type="button" class="bp-btn" data-bp="confirm-no"></button>
            </div>
        </div>
    </section>

    <section class="bp-card bp-card--ask" data-bp="sheet" hidden>
        <p class="bp-question">Blatt verbraucht?</p>
        <div class="bp-muted" data-bp="sheet-detail"></div>
        <div class="bp-actions bp-actions--row">
            <button type="button" class="bp-btn" data-sheet="yes">Ja</button>
            <button type="button" class="bp-btn" data-sheet="no">Nein</button>
        </div>
    </section>
