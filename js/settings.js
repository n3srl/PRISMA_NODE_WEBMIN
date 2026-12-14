/**
 *
 * @author: N3 S.r.l.
 */


// Format bytes utility function
function formatBytes(a, b = 2, k = 1024) {
    with (Math) {
        let d = floor(log(a) / log(k));
        return 0 == a ? "0 Bytes" : parseFloat((a / pow(k, d)).toFixed(max(0, b))) + " " + ["Bytes", "KB", "MB", "GB", "TB", "PB", "EB", "ZB", "YB"][d];
    }
}

// Free temporary media folder
function cleanMedia() {
    $.ajax({
        url: "/lib/ft/V2/freeturefinal/storage/clean",
        method: "POST",
        success: function (json) {
            defaultSuccess(_("Spazio liberato con successo")); 
            loadMediaStorageInfo();
        }
    });
}

// Get media storage info
function loadMediaStorageInfo() {
    $.get("/lib/ft/V2/freeturefinal/media/info", function (json) {
        var data = JSON.parse(json).data;
        $("#mediausagelbl").html(_("Spazio occupato dai media: ") + formatBytes(data)); 
    });
}

// Get if media preview is enabled
function checkIfMediaPreviewIsEnabled() {
    $.get("/lib/ft/V2/freeturefinal/media/preview", function (json) {
        var data = JSON.parse(json).data;
        $("#enable-media-preview").attr("checked", data);
    });
}

// Enable detections previews
$("#enable-media-preview").on('change', function (event) {
    var enablePreview = $("#enable-media-preview").is(":checked");
    $.post('/lib/ft/V2/freeturefinal/media/preview', { mediaPreview: enablePreview },
        function (data) {
            loadMediaStorageInfo();
        });
});

// Get if media processing is enabled
function checkIfMediaProcessingIsEnabled() {
    $.get("/lib/ft/V2/freeturefinal/media/processing", function (json) {
        var data = JSON.parse(json).data;
        $("#enable-media-processing").attr("checked", data);
    });
}

// Enable detections processings
$("#enable-media-processing").on('change', function (event) {
    var enableProcessing = $("#enable-media-processing").is(":checked");
    $.post('/lib/ft/V2/freeturefinal/media/processing', { mediaProcessing: enableProcessing },
        function (data) {
            loadMediaStorageInfo();
        });
});

$(document).ready(function () {
    loadMediaStorageInfo();
    checkIfMediaPreviewIsEnabled();
    checkIfMediaProcessingIsEnabled();
});

// Persist overlay preferences independently of the preview/download toggles.
$(function () {
    var compass = $('#enable-preview-compass');
    var grid = $('#enable-preview-equatorial-grid');
    if (!compass.length) return;
    var controls = compass.add(grid);
    var saved;
    var endpoint = '/lib/ft/V2/freeturefinal/media/overlays';
    function populate(data) {
        compass.prop('checked', data.previewCompass);
        grid.prop('checked', data.previewEquatorialGrid);
    }
    function failure(xhr) {
        if (saved) populate(saved);
        var response = xhr.responseJSON || {};
        $('#preview-overlays-status').text(response.message || _('Impossibile salvare o leggere le impostazioni degli overlay.')).addClass('text-danger');
    }
    $.ajax({url: endpoint, dataType: 'json'}).done(function (response) {
        saved = response.data;
        populate(saved);
        controls.prop('disabled', false);
    }).fail(failure);
    controls.on('change', function () {
        var data = {previewCompass: compass.is(':checked'), previewEquatorialGrid: grid.is(':checked')};
        controls.prop('disabled', true);
        $('#preview-overlays-status').text(_('Salvataggio in corso...')).removeClass('text-danger');
        $.ajax({url: '/lib/core/v1/csfr', dataType: 'json'}).then(function (csrf) {
            return $.ajax({url: endpoint, type: 'PUT', contentType: 'application/json', dataType: 'json',
                data: JSON.stringify({token: csrf.data.token, data: data})});
        }).done(function (response) {
            saved = response.data;
            populate(saved);
            $('#preview-overlays-status').text(_('Impostazioni degli overlay salvate.'));
        }).fail(failure).always(function () { controls.prop('disabled', false); });
    });
});
