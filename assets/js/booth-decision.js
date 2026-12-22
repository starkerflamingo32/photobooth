// The operator's decisions and their confirmations (FSD Appendix C, FR-12b.4, FR-12b.22, FR-12b.40),
// shared by the operator panel (booth-printer.js) and the staff view on the booth screen
// (booth-staff.js, FR-12d.4).
window.boothDecision = {
    TEXT: {
        'foto-da': 'Foto ist da',
        'foto-fehlt': 'Foto fehlt',
        behoben: 'Behoben – nochmal drucken'
    },

    PROMPTS: {
        'foto-da': (c) => ({
            text: c + ': Foto ist da – bestätigen?',
            yes: 'Bestätigen',
            no: 'Abbrechen',
            via: 'confirm'
        }),
        behoben: (c) => ({
            text: c + ': Behoben – nochmal drucken?',
            yes: 'Bestätigen',
            no: 'Abbrechen',
            via: 'confirm'
        }),
        confirm: (c) => ({
            text: c + ': Foto fehlt – nochmal drucken?',
            yes: 'Bestätigen',
            no: 'Abbrechen',
            via: 'confirm'
        }),
        // FR-12b.22, FR-12b.23
        'power-cycle': () => ({
            text: 'Der Drucker hat das Foto vielleicht noch und druckt es nach dem Beheben. Bitte Drucker aus- und wieder einschalten.',
            yes: 'Drucker wurde aus- und eingeschaltet – Foto fehlt bestätigen',
            no: 'Abbrechen',
            via: 'power-cycle'
        }),
        // FR-12b.40, FR-12b.41
        wait: () => ({
            text: 'Hat der Drucker wirklich nicht gedruckt? Nach dem Beheben druckt er das Foto oft erst nach bis zu 20 Sekunden von selbst. Bitte 20 Sekunden warten.',
            yes: 'Trotzdem senden',
            no: 'Abbrechen und warten',
            via: 'wait'
        })
    }
};
