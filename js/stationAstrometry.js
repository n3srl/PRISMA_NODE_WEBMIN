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

    form.on('submit', function (event) {
        event.preventDefault();
        if (!form[0].checkValidity()) {
            form[0].reportValidity();
            return;
        }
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
