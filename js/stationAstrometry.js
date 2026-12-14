/* Monthly station calibration; uses the same CSRF envelope as other settings. */
$(function () {
    var endpoint = '/lib/ft/V2/freeturefinal/astrometry/monthly';
    var form = $('#monthly-astrometry-form');
    var fields = ['camera_code', 'month_start', 'model', 'star_count', 'residual_az', 'residual_zd', 'fits_rotate'];
    var coefficients = ['a0', 'xo', 'yo', 'xz', 'yz', 'v', 's', 'd', 'j', 'phi'];
    var saved = null;

    function status(message, error) {
        $('#monthly-astrometry-status').text(message).toggleClass('text-danger', !!error);
    }

    function editing(enabled) {
        form.find('input').prop('disabled', !enabled)
            .toggleClass('input-enabled', enabled).toggleClass('input-disabled', !enabled);
        $('#monthly-astrometry-edit').toggle(!enabled);
        $('#monthly-astrometry-save, #monthly-astrometry-undo').toggle(enabled);
    }

    function populate(data) {
        fields.forEach(function (key) {
            var value = data && data[key] != null ? data[key] : '';
            if (key === 'month_start') value = value.slice(0, 7);
            if (key === 'fits_rotate' && value === '') value = 1;
            $('#astrometry-' + key).val(value);
        });
        coefficients.forEach(function (key) {
            $('#astrometry-' + key).val(data && data.parameters ? data.parameters[key] : '');
        });
        $('#astrometry-imported-reference').text(data && data.solution_reference
            ? _('Riferimento importato: ') + data.solution_reference + ' (' + data.solution_date + ')'
            : data && data.fallback_from_reference ? _('Riferimento non disponibile: ') + data.fallback_from_reference + _('. Usata ultima mensile disponibile: ') + data.month_start.slice(0, 7) : '').toggleClass('text-warning', !!(data && data.fallback_from_reference));
        var history = data && Array.isArray(data.history) ? data.history : [];
        $('#astrometry-history-summary').text(!data ? _('Nessuna calibrazione salvata.') : history.length
            ? _('Selezione automatica per data FITS: ') + history.length + _(' soluzioni salvate, dal ') + history[0].solution_date + _(' al ') + history[history.length - 1].solution_date + _('. I campi mostrano la soluzione piu recente.')
            : _('Soluzione singola: applicata a tutte le immagini, anche precedenti.'));
        $('#astrometry-history-list').text(history.map(function (entry) { return entry.solution_date + ' — ' + entry.solution_reference; }).join('\n'));
    }

    function failed(xhr) {
        var response = xhr.responseJSON;
        if (!response) {
            try { response = JSON.parse(xhr.responseText); } catch (e) { response = {}; }
        }
        status(response.message || _('Operazione non riuscita. Riprova.'), true);
    }

    $.ajax({url: endpoint, dataType: 'json'}).done(function (response) {
        if (!response.result) {
            status(response.message, true);
            return;
        }
        saved = response.data;
        populate(saved);
        $('#monthly-astrometry-edit').prop('disabled', false);
        status(saved ? _('Calibrazione caricata dal file di configurazione.') : _('Nessuna calibrazione mensile salvata. Premi MODIFICA per inserirla.'));
    }).fail(failed);

    $('#monthly-astrometry-edit').on('click', function () {
        editing(true);
        status('');
    });
    $('#monthly-astrometry-undo').on('click', function () {
        populate(saved);
        editing(false);
        status(_('Modifiche annullate.'));
    });

    function importCalibration(reference) {
        var inputsWereDisabled = form.find('input').first().prop('disabled');
        form.find('button, input').prop('disabled', true);
        $('#detection-astrometry-import').prop('disabled', true);
        status(_('Lettura del codice stazione da Freeture...'));
        var imported = false;
        $.ajax({url: '/lib/ft/V2/freeturefinal/astrometry/grafana', dataType: 'json'}).then(function (response) {
            if (!response.result) {
                status(response.message || _('Impossibile leggere il codice stazione.'), true);
                return null;
            }
            var cameraCode = response.data.camera_code;
            var selection = reference ? _('Importare da Grafana la soluzione indicata nel report della detection: ') + reference + ' (' + cameraCode + ')'
                : _('Sincronizzare da Grafana tutte le soluzioni indicizzate per la stazione ') + cameraCode + _('. Le preview sceglieranno la soluzione per data FITS. Se l indice e vuoto verra salvata l ultima mensile disponibile.');
            if (reference) selection += _('. Se assente, verra usata l ultima mensile disponibile per questa stazione.');
            if (!window.confirm(selection +
                    '?\n\n' + _('La calibrazione salvata, l eventuale storico e le modifiche manuali non salvate saranno sovrascritti. I dati verranno salvati subito nel file di configurazione Freeture. La rotazione FITS gia salvata viene mantenuta.'))) {
                status(_('Importazione annullata.'));
                return null;
            }
            status(reference ? _('Recupero e salvataggio della calibrazione da Grafana...') : _('Sincronizzazione e salvataggio delle soluzioni da Grafana...'));
            return $.ajax({url: '/lib/core/v1/csfr', dataType: 'json'}).then(function (csrf) {
                var request = {confirmed: true, camera_code: cameraCode};
                if (reference) request.solution_reference = reference;
                return $.ajax({url: '/lib/ft/V2/freeturefinal/astrometry/grafana', type: 'POST',
                    contentType: 'application/json', dataType: 'json', timeout: 90000,
                    data: JSON.stringify({token: csrf.data.token, data: request})});
            });
        }).done(function (response) {
            if (!response) return;
            if (!response.result) { status(response.message, true); return; }
            saved = response.data;
            populate(saved);
            editing(false);
            imported = true;
            status(saved.history && saved.history.length
                ? _('Sincronizzate ') + saved.history.length + _(' soluzioni per ') + saved.camera_code + _('. Le preview usano lo storico locale in base alla data FITS.')
                : (reference ? _('Calibrazione importata e salvata per ') : _('Indice vuoto: salvata l ultima mensile disponibile per ')) + saved.camera_code + ' (' + saved.month_start.slice(0, 7) + ').');
        }).fail(function (error) {
            if (error instanceof Error) status(error.message, true);
            else failed(error);
        }).always(function () {
            form.find('button').prop('disabled', false);
            $('#detection-astrometry-import').prop('disabled', false);
            if (!imported) form.find('input').prop('disabled', inputsWereDisabled);
        });
    }
    $('#monthly-astrometry-import').on('click', function () { importCalibration(null); });
    $('#detection-astrometry-import').on('click', function () {
        var reference = ($('#astrometry-solution-reference').val() || '').trim();
        if (!reference) { status(_('Incollare il valore della riga solution = del report IDL della detection.'), true); return; }
        importCalibration(reference);
    });

    form.on('submit', function (event) {
        event.preventDefault();
        if (!form[0].checkValidity()) {
            form[0].reportValidity();
            return;
        }
        if (saved && saved.history && saved.history.length && !window.confirm(_('Il salvataggio manuale sostituira lo storico sincronizzato con questa soluzione singola, applicata a tutte le immagini. Continuare?'))) return;
        var data = {parameters: {}};
        fields.forEach(function (key) { data[key] = $('#astrometry-' + key).val(); });
        data.month_start += '-01';
        coefficients.forEach(function (key) { data.parameters[key] = $('#astrometry-' + key).val(); });
        form.find('button').prop('disabled', true);
        status(_('Salvataggio in corso...'));
        // Fetch explicitly so a CSRF request failure also restores the controls.
        $.ajax({url: '/lib/core/v1/csfr', dataType: 'json'}).then(function (csrf) {
            return $.ajax({
                url: endpoint,
                type: 'PUT',
                contentType: 'application/json',
                dataType: 'json',
                data: JSON.stringify({token: csrf.data.token, data: data})
            });
        }).done(function (response) {
            if (!response.result) {
                status(response.message, true);
                return;
            }
            saved = response.data;
            populate(saved);
            editing(false);
            status(_('Calibrazione salvata nel file di configurazione Freeture.'));
        }).fail(failed).always(function () {
            form.find('button').prop('disabled', false);
        });
    });
});
