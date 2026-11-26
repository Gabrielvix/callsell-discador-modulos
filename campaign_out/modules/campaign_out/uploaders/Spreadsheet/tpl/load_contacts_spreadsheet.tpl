<link rel="stylesheet" href="modules/{$UPLOAD_MODULE}/uploaders/Spreadsheet/css/upload_wizard.css" />

<div id="cc-upload-wizard"
     class="cc-upload-wizard"
     data-module-name="{$UPLOAD_MODULE|escape:'html'}"
     data-lbl-ignore="{$LBL_IGNORE|escape:'html'}"
     data-lbl-phone="{$LBL_MAP_PHONE|escape:'html'}"
     data-lbl-cnpj="{$LBL_MAP_CNPJ|escape:'html'}"
     data-lbl-name="{$LBL_MAP_NAME|escape:'html'}"
     data-lbl-extra="{$LBL_EXTRA_FIELD|escape:'html'}">

    <div class="cc-upload-steps-nav" aria-label="Progresso do upload">
        <div class="cc-step-item active" data-step="1">
            <span class="cc-step-num">1</span>
            <span class="cc-step-label">{$LBL_STEP_UPLOAD}</span>
        </div>
        <div class="cc-step-item" data-step="2">
            <span class="cc-step-num">2</span>
            <span class="cc-step-label">{$LBL_STEP_MAP}</span>
        </div>
        <div class="cc-step-item" data-step="3">
            <span class="cc-step-num">3</span>
            <span class="cc-step-label">{$LBL_STEP_CONFIRM}</span>
        </div>
    </div>

    <input type="hidden" id="cc_upload_token" value="" />

    <div id="cc_upload_alert" class="cc-upload-alert" role="alert"></div>

    <div id="cc_upload_step1" class="cc-upload-step">
        <div class="cc-upload-panel">
            <h4>{$LBL_STEP_UPLOAD}</h4>
            <p class="cc-panel-desc">Envie CSV ou XLSX. O sistema detecta separador e cabeçalho automaticamente.</p>

            <label class="cc-file-drop" id="cc_file_drop" for="cc_upload_file">
                <div class="cc-file-drop-icon">&#128196;</div>
                <div class="cc-file-drop-title">Clique ou arraste a planilha aqui</div>
                <div class="cc-file-drop-hint">CSV, TXT ou XLSX — até dezenas de milhares de linhas</div>
                <div class="cc-file-name" id="cc_file_name"></div>
            </label>
            <input type="file" id="cc_upload_file" name="phonefile" accept=".csv,.txt,.xlsx,.xls" />

            <div class="cc-form-row">
                <label for="cc_upload_encoding">{$LBL_ENCODING}</label>
                <select id="cc_upload_encoding" name="encoding">
                    <option value="UTF-8">UTF-8</option>
                    <option value="ISO-8859-1">ISO-8859-1 (Latin1)</option>
                    <option value="Windows-1252">Windows-1252</option>
                </select>
            </div>
            <div class="cc-form-row cc-checkbox-row">
                <span></span>
                <label><input type="checkbox" id="cc_upload_has_header" checked="checked" /> {$LBL_HAS_HEADER}</label>
            </div>

            <div class="cc-upload-actions">
                <button type="button" class="cc-btn cc-btn-primary" id="cc_btn_preview">{$LBL_PREVIEW}</button>
            </div>
        </div>
    </div>

    <div id="cc_upload_step2" class="cc-upload-step" style="display:none;">
        <div class="cc-upload-panel">
            <h4>{$LBL_STEP_MAP}</h4>
            <p class="cc-panel-desc">{$LBL_PHONE_COLUMN} e {$LBL_MAP_CNPJ}: <span class="required">*</span> — demais colunas são opcionais e aparecem para o agente na chamada.</p>

            <div class="cc-dial-options">
                <p class="cc-panel-desc cc-dial-optional">{$LBL_LD_OPTIONAL}</p>
                <div class="cc-form-row cc-checkbox-row">
                    <span></span>
                    <label>
                        <input type="checkbox" id="cc_add_ld_prefix" />
                        {$LBL_ADD_LD_PREFIX}
                    </label>
                </div>
                <div class="cc-form-row cc-dial-ddd-row">
                    <label for="cc_local_ddd">{$LBL_LOCAL_DDD}</label>
                    <input type="number" id="cc_local_ddd" name="local_ddd" value="27" min="11" max="99" step="1" disabled="disabled" />
                </div>
                <p class="cc-panel-desc cc-dial-hint">{$LBL_ADD_LD_HINT}</p>
                <p id="cc_ld_prefix_summary" class="cc-ld-prefix-summary" style="display:none;"></p>
            </div>

            <div class="cc-replace-options">
                <p class="cc-panel-desc cc-replace-hint"><strong>{$LBL_REPLACE_CONTACTS}</strong> — {$LBL_REPLACE_HINT}</p>
            </div>

            <div id="cc_mapping_table" class="cc-mapping-wrap"></div>

            <div class="cc-preview-wrap">
                <h5>{$LBL_PREVIEW_DIAL}</h5>
                <p class="cc-panel-desc cc-preview-hint">{$LBL_PREVIEW_DIAL_HINT}</p>
                <div id="cc_preview_table" class="cc-preview-scroll"></div>
            </div>

            <div class="cc-upload-actions">
                <button type="button" class="cc-btn cc-btn-secondary" id="cc_btn_back1">{$LBL_BACK}</button>
                <button type="button" class="cc-btn cc-btn-primary" id="cc_btn_validate">{$LBL_VALIDATE}</button>
            </div>
        </div>
    </div>

    <div id="cc_upload_step3" class="cc-upload-step" style="display:none;">
        <div class="cc-upload-panel">
            <h4>{$LBL_STEP_CONFIRM}</h4>
            <p class="cc-panel-desc">Revise os números abaixo antes de importar para a campanha.</p>
            <div id="cc_validate_stats"></div>
            <div class="cc-upload-actions">
                <button type="button" class="cc-btn cc-btn-secondary" id="cc_btn_back2">{$LBL_BACK}</button>
                <button type="button" class="cc-btn cc-btn-success" id="cc_btn_import">{$LBL_IMPORT}</button>
            </div>
        </div>
    </div>
</div>
<script type="text/javascript" src="{$UPLOAD_WIZARD_JS}"></script>
