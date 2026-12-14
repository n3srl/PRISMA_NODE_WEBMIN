<div class="col-md-12 col-sm-12 col-xs-12">
    <div class="x_panel">
        <div class="x_title">
            <h2><?= _('Calibrazione astrometrica') ?></h2>
            <div class="clearfix"></div>
        </div>
        <div class="x_content">
            <p><?= _('Sincronizza da Grafana tutte le soluzioni nell indice della stazione salvata in Freeture: le preview scelgono automaticamente la soluzione relativa alla data del FITS. Se l indice e vuoto viene salvata l ultima mensile disponibile. Puoi anche inserire a mano una soluzione singola. Tutti i dati rimangono nel file di configurazione Freeture. I campi con * sono obbligatori.') ?></p>
            <p id="astrometry-history-summary" class="help-block"></p>
            <details><summary><?= _('Elenco delle soluzioni salvate') ?></summary><pre id="astrometry-history-list" style="max-height:240px;overflow:auto"></pre></details>
            <form id="monthly-astrometry-form" class="form-horizontal file-upload">
                <?php
                $astrometryFields = array(
                    'camera_code' => array('Codice camera *', 'text', 'ITLO06'),
                    'month_start' => array('Mese della calibrazione *', 'month', '2026-11'),
                    'model' => array('Modello *', 'text', 'proj_rotz_exp1_asym'),
                    'fits_rotate' => array('Rotazione FITS IDL (0-7)', 'number', '1'),
                    'star_count' => array('Numero di stelle', 'number', '11270'),
                    'residual_az' => array('Residuo azimut (arcmin)', 'number', '25.81'),
                    'residual_zd' => array('Residuo distanza zenitale (arcmin)', 'number', '42.56')
                );
                foreach ($astrometryFields as $key => $field) { ?>
                    <div class="col-md-4 col-sm-6 col-xs-12 form-group">
                        <label for="astrometry-<?= $key ?>"><?= _($field[0]) ?></label>
                        <input id="astrometry-<?= $key ?>" name="<?= $key ?>" type="<?= $field[1] ?>"
                               class="form-control input-disabled" placeholder="<?= $field[2] ?>" disabled
                               <?= in_array($key, array('camera_code', 'month_start', 'model')) ? 'required' : '' ?>
                               <?= $field[1] === 'text' ? 'maxlength="128"' : '' ?>
                               <?= $field[1] === 'number' ? 'min="0" step="' . (in_array($key, array('star_count', 'fits_rotate')) ? '1' : 'any') . '"' : '' ?>
                               <?= $key === 'fits_rotate' ? 'max="7"' : '' ?>>
                    </div>
                <?php } ?>
                <div class="clearfix"></div>
                <p class="help-block"><?= _('Per gli overlay usa la rotazione della configurazione PASCAL con cui hai calibrato le immagini (standard PRISMA: 1). La calibrazione deve corrispondere alla camera e alla risoluzione dei FITS.') ?></p>
                <h4><?= _('Coefficienti del modello') ?></h4>
                <?php foreach (array('a0', 'xo', 'yo', 'xz', 'yz', 'v', 's', 'd', 'j', 'phi') as $key) { ?>
                    <div class="col-md-3 col-sm-4 col-xs-6 form-group">
                        <label for="astrometry-<?= $key ?>"><?= $key ?> *</label>
                        <input id="astrometry-<?= $key ?>" name="<?= $key ?>" type="number" step="any"
                               class="form-control input-disabled" required disabled>
                    </div>
                <?php } ?>
                <div class="clearfix"></div>
                <p id="monthly-astrometry-status" role="status" aria-live="polite"></p>
                <p id="astrometry-imported-reference" class="help-block"></p>
                <button id="monthly-astrometry-import" type="button" class="btn btn-info"><?= _('SINCRONIZZA SOLUZIONI DA GRAFANA') ?></button>
                <button id="monthly-astrometry-edit" type="button" class="btn btn-success btn-blue-success" disabled><?= _('MODIFICA') ?></button>
                <button id="monthly-astrometry-save" type="submit" class="btn btn-success" style="display:none"><?= _('SALVA CALIBRAZIONE') ?></button>
                <button id="monthly-astrometry-undo" type="button" class="btn btn-warning" style="display:none"><?= _('ANNULLA') ?></button>
            </form>
            <hr>
            <h4><?= _('Soluzione usata per una detection') ?></h4>
            <p><?= _('La pipeline IDL sceglie la soluzione da dir_solutions in base alla data della detection e registra il riferimento nella riga solution = del report elaborato. L ultima mensile non coincide necessariamente con quella usata. Incolla qui il valore dopo il segno = per importare i coefficienti della stessa camera e data da Grafana. Se la soluzione manca, viene importata l ultima mensile disponibile con un messaggio esplicito.') ?></p>
            <label for="astrometry-solution-reference"><?= _('Riferimento solution del report IDL') ?></label>
            <input id="astrometry-solution-reference" type="text" maxlength="1024" class="form-control" placeholder="ITLO06_202510">
            <button id="detection-astrometry-import" type="button" class="btn btn-info"><?= _('IMPORTA SOLUZIONE DETECTION') ?></button>
            <p class="help-block"><?= _('Grafana fornisce i coefficienti indicizzati per data, non il contenuto del file .ini della pipeline. La rotazione FITS va verificata nella configurazione PASCAL/IDL e viene mantenuta per tutte le soluzioni sincronizzate. Il salvataggio manuale o l importazione di una detection sostituiscono lo storico con una soluzione singola per tutte le preview. Una modifica manuale rimuove il riferimento importato.') ?></p>
        </div>
    </div>
</div>
