(function () {
    var wizardState = {
        headers: [],
        rows: [],
        phoneGuess: 0,
        cnpjGuess: null,
        dialOptions: { add_ld_prefix: '', local_ddd: 27, replace_contacts: '1' }
    };

    function $root() {
        return $('#cc-upload-wizard');
    }

    function moduleName() {
        return $root().data('module-name') || 'campaign_out';
    }

    function label(key, fallback) {
        var v = $root().data(key);
        return v ? String(v) : fallback;
    }

    function campaignId() {
        return $('input[name="id_campaign"]').val();
    }

    function ajaxUrl(extraParams) {
        var params = $.extend({
            menu: moduleName(),
            action: 'load_contacts',
            rawmode: 'yes',
            id_campaign: campaignId(),
            uploader: 'Spreadsheet'
        }, extraParams || {});
        return 'index.php?' + $.param(params);
    }

    function showAlert(msg) {
        $('#cc_upload_alert').addClass('error').text(msg).show();
    }

    function hideAlert() {
        $('#cc_upload_alert').removeClass('error').text('').hide();
    }

    function setLoading($btn, loading) {
        if (loading) {
            $btn.data('orig-html', $btn.html());
            $btn.prop('disabled', true).html('<span class="cc-upload-loading"></span> Aguarde...');
        } else {
            $btn.prop('disabled', false).html($btn.data('orig-html') || $btn.text());
        }
    }

    function updateStepNav(step) {
        $('.cc-upload-steps-nav .cc-step-item').each(function () {
            var s = parseInt($(this).data('step'), 10);
            $(this).removeClass('active done');
            if (s < step) {
                $(this).addClass('done');
            } else if (s === step) {
                $(this).addClass('active');
            }
        });
    }

    function showStep(n) {
        hideAlert();
        $('.cc-upload-step').hide();
        $('#cc_upload_step' + n).show();
        updateStepNav(n);
        if ($('#cc-upload-wizard').length) {
            $('input[name="save"]').hide();
        }
    }

    function buildMappingTable() {
        var lblIgnore = label('lblIgnore', 'Ignorar');
        var lblPhone = label('lblPhone', 'Telefone (obrigatório)');
        var lblCnpj = label('lblCnpj', 'CNPJ (obrigatório)');
        var lblName = label('lblName', 'Nome do contato');
        var lblExtra = label('lblExtra', 'Campo extra para agente');

        var html = '<table><thead><tr><th>Coluna da planilha</th><th>Mapeamento</th><th>Rótulo no agente</th></tr></thead><tbody>';
        var i, j;
        for (i = 0; i < wizardState.headers.length; i++) {
            var selected = 'ignore';
            if (i === wizardState.phoneGuess) {
                selected = 'phone';
            } else if (wizardState.cnpjGuess !== null && i === wizardState.cnpjGuess) {
                selected = 'cnpj';
            }
            html += '<tr><td><strong>' + escapeHtml(wizardState.headers[i]) + '</strong></td><td>';
            html += '<select class="cc-map-type" data-col="' + i + '">';
            html += option('ignore', lblIgnore, selected);
            html += option('phone', lblPhone, selected);
            html += option('cnpj', lblCnpj, selected);
            html += option('name', lblName, selected);
            html += option('extra', lblExtra, selected);
            html += '</select></td><td>';
            html += '<input type="text" class="cc-map-label" data-col="' + i + '" value="' + escapeHtml(wizardState.headers[i]) + '" />';
            html += '</td></tr>';
        }
        html += '</tbody></table>';
        $('#cc_mapping_table').html(html);

        syncLabelFields();
        $('.cc-map-type').off('change.ccpreview').on('change.ccpreview', function () {
            syncLabelFields();
            refreshPreviewTable();
        });

        refreshPreviewTable();
    }

    function normalizePhone(raw) {
        var digits = String(raw || '').replace(/\D+/g, '');
        if (digits.length > 11 && digits.indexOf('55') === 0) {
            digits = digits.substr(2);
        }
        return digits;
    }

    function applyOutboundPrefix(digits, localDdd) {
        if (!digits || digits.charAt(0) === '0') {
            return digits;
        }
        if (digits.length < 10) {
            return digits;
        }
        var ddd = parseInt(digits.substr(0, 2), 10);
        if (ddd === localDdd) {
            return digits;
        }
        return '0' + digits;
    }

    function getPhoneColumnIndex() {
        var col = null;
        $('.cc-map-type').each(function () {
            if ($(this).val() === 'phone') {
                col = parseInt($(this).data('col'), 10);
            }
        });
        return col;
    }

    function formatPreviewPhone(raw, enabled, localDdd) {
        var original = String(raw || '');
        if (!original) {
            return '';
        }
        if (!enabled) {
            return escapeHtml(original);
        }
        var norm = normalizePhone(original);
        var transformed = applyOutboundPrefix(norm, localDdd);
        if (transformed && transformed !== norm && transformed.charAt(0) === '0') {
            return escapeHtml(original) +
                ' <span class="cc-phone-arrow">→</span> ' +
                '<span class="cc-phone-preview">' + escapeHtml(transformed) + '</span>';
        }
        return escapeHtml(original);
    }

    function syncDialOptionsUi() {
        var enabled = $('#cc_add_ld_prefix').is(':checked');
        $('#cc_local_ddd').prop('disabled', !enabled);
        $('.cc-dial-options').toggleClass('cc-dial-active', enabled);
    }

    function refreshPreviewTable() {
        syncDialOptionsUi();
        var dialOpts = collectDialOptions();
        var enabled = !!dialOpts.add_ld_prefix;
        var localDdd = dialOpts.local_ddd;
        var phoneCol = getPhoneColumnIndex();
        var prefixedCount = 0;
        var i, j;

        var preview = '<table><thead><tr>';
        for (i = 0; i < wizardState.headers.length; i++) {
            preview += '<th>' + escapeHtml(wizardState.headers[i]) + '</th>';
        }
        preview += '</tr></thead><tbody>';
        for (i = 0; i < wizardState.rows.length; i++) {
            preview += '<tr>';
            for (j = 0; j < wizardState.headers.length; j++) {
                var raw = wizardState.rows[i][j] || '';
                if (j === phoneCol && raw) {
                    var norm = normalizePhone(raw);
                    if (enabled) {
                        var transformed = applyOutboundPrefix(norm, localDdd);
                        if (transformed !== norm && transformed.charAt(0) === '0') {
                            prefixedCount++;
                        }
                    }
                    preview += '<td>' + formatPreviewPhone(raw, enabled, localDdd) + '</td>';
                } else {
                    preview += '<td>' + escapeHtml(raw) + '</td>';
                }
            }
            preview += '</tr>';
        }
        preview += '</tbody></table>';
        $('#cc_preview_table').html(preview);

        var $summary = $('#cc_ld_prefix_summary');
        if (enabled && phoneCol !== null) {
            $summary.show().text(
                prefixedCount + ' número(s) na prévia receberão o 0 de longa distância (DDD local: ' + localDdd + ').'
            );
        } else {
            $summary.hide().text('');
        }
    }

    function syncLabelFields() {
        $('.cc-map-type').each(function () {
            var col = $(this).data('col');
            var $label = $('.cc-map-label[data-col="' + col + '"]');
            if ($(this).val() === 'extra') {
                $label.prop('disabled', false).removeClass('cc-label-disabled');
            } else {
                $label.prop('disabled', true).addClass('cc-label-disabled');
            }
        });
    }

    function option(val, labelText, selected) {
        return '<option value="' + val + '"' + (val === selected ? ' selected' : '') + '>' + escapeHtml(labelText) + '</option>';
    }

    function escapeHtml(s) {
        return String(s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function collectMapping() {
        var mapping = {};
        var labels = {};
        $('.cc-map-type').each(function () {
            mapping[$(this).data('col')] = $(this).val();
        });
        $('.cc-map-label').each(function () {
            labels[$(this).data('col')] = $(this).val();
        });
        return { mapping: mapping, labels: labels };
    }

    function collectDialOptions() {
        var ddd = parseInt($('#cc_local_ddd').val(), 10);
        if (isNaN(ddd) || ddd < 11 || ddd > 99) {
            ddd = 27;
            $('#cc_local_ddd').val(ddd);
        }
        return {
            add_ld_prefix: $('#cc_add_ld_prefix').is(':checked') ? '1' : '',
            local_ddd: ddd,
            replace_contacts: '1'
        };
    }

    function hasMappingType(payload, type) {
        var k;
        for (k in payload.mapping) {
            if (payload.mapping[k] === type) {
                return true;
            }
        }
        return false;
    }

    function bindFileDrop() {
        var $drop = $('#cc_file_drop');
        var $input = $('#cc_upload_file');

        $input.on('change', function () {
            var name = (this.files && this.files[0]) ? this.files[0].name : '';
            $('#cc_file_name').text(name ? 'Arquivo: ' + name : '');
        });

        $drop.on('dragover dragenter', function (e) {
            e.preventDefault();
            e.stopPropagation();
            $(this).addClass('cc-dragover');
        });
        $drop.on('dragleave drop', function (e) {
            e.preventDefault();
            e.stopPropagation();
            $(this).removeClass('cc-dragover');
        });
        $drop.on('drop', function (e) {
            var files = e.originalEvent.dataTransfer.files;
            if (files && files.length) {
                $input[0].files = files;
                $input.trigger('change');
            }
        });
    }

    function renderStats(s) {
        var html = '<div class="cc-stats-grid">' +
            '<div class="cc-stat-card ok"><div class="cc-stat-value">' + s.inserted + '</div><div class="cc-stat-label">Válidos para importar</div></div>' +
            '<div class="cc-stat-card warn"><div class="cc-stat-value">' + s.skipped_invalid + '</div><div class="cc-stat-label">Números inválidos</div></div>' +
            '<div class="cc-stat-card warn"><div class="cc-stat-value">' + (s.skipped_invalid_cnpj || 0) + '</div><div class="cc-stat-label">CNPJ inválido ou vazio</div></div>' +
            '<div class="cc-stat-card muted"><div class="cc-stat-value">' + s.skipped_file_dup + '</div><div class="cc-stat-label">Duplicados no arquivo</div></div>' +
            '<div class="cc-stat-card muted"><div class="cc-stat-value">' + s.skipped_duplicate + '</div><div class="cc-stat-label">Já na campanha</div></div>';
        if (wizardState.dialOptions.add_ld_prefix) {
            html += '<div class="cc-stat-card info"><div class="cc-stat-value">' + (s.prefixed_ld || 0) + '</div><div class="cc-stat-label">Com 0 de longa distância</div></div>';
        }
        html += '<div class="cc-stat-card warn"><div class="cc-stat-value">' + (s.removed_existing || 0) + '</div><div class="cc-stat-label">Contatos atuais a remover</div></div>';
        html += '<div class="cc-stat-card muted"><div class="cc-stat-value">' + s.total_rows + '</div><div class="cc-stat-label">Linhas analisadas</div></div></div>';
        return html;
    }

    $('#cc_btn_preview').on('click', function () {
        hideAlert();
        var $btn = $(this);
        var fileInput = $('#cc_upload_file')[0];
        if (!fileInput.files || !fileInput.files.length) {
            showAlert('Selecione um arquivo antes de continuar.');
            return;
        }

        var fd = new FormData();
        fd.append('phonefile', fileInput.files[0]);
        fd.append('encoding', $('#cc_upload_encoding').val());
        if ($('#cc_upload_has_header').is(':checked')) {
            fd.append('has_header', '1');
        }

        setLoading($btn, true);
        $.ajax({
            url: ajaxUrl({ uploader_action: 'preview' }),
            type: 'POST',
            data: fd,
            processData: false,
            contentType: false,
            dataType: 'json'
        }).done(function (resp) {
            if (!resp || resp.status !== 'ok') {
                showAlert((resp && resp.message) ? resp.message : 'Erro ao ler arquivo.');
                return;
            }
            wizardState.headers = resp.headers;
            wizardState.rows = resp.rows;
            wizardState.phoneGuess = resp.phone_guess;
            wizardState.cnpjGuess = (typeof resp.cnpj_guess === 'number') ? resp.cnpj_guess : null;
            wizardState.dialOptions = { add_ld_prefix: '', local_ddd: 27, replace_contacts: '1' };
            $('#cc_upload_token').val(resp.token);
            $('#cc_add_ld_prefix').prop('checked', false);
            $('#cc_local_ddd').val(27);
            buildMappingTable();
            showStep(2);
        }).fail(function (xhr) {
            var msg = 'Falha na comunicação com o servidor.';
            if (xhr.responseText) {
                try {
                    var j = JSON.parse(xhr.responseText);
                    if (j.message) { msg = j.message; }
                    else if (j.status === 'error' && j.message) { msg = j.message; }
                } catch (e) {
                    if (xhr.status === 200) {
                        msg = 'Resposta inválida do servidor. Recarregue a página (Ctrl+F5) e tente novamente.';
                    }
                }
            }
            showAlert(msg);
        }).always(function () {
            setLoading($btn, false);
        });
    });

    $('#cc_btn_validate').on('click', function () {
        hideAlert();
        var $btn = $(this);
        var payload = collectMapping();
        if (!hasMappingType(payload, 'phone')) {
            showAlert('Mapeie ao menos uma coluna como Telefone.');
            return;
        }
        if (!hasMappingType(payload, 'cnpj')) {
            showAlert('Mapeie ao menos uma coluna como CNPJ.');
            return;
        }
        wizardState.dialOptions = collectDialOptions();
        setLoading($btn, true);
        $.post(ajaxUrl({ uploader_action: 'validate' }), $.extend({
            token: $('#cc_upload_token').val(),
            mapping: JSON.stringify(payload)
        }, wizardState.dialOptions), function (resp) {
            if (!resp || resp.status !== 'ok') {
                showAlert((resp && resp.message) ? resp.message : 'Erro na validação.');
                return;
            }
            $('#cc_validate_stats').html(renderStats(resp.stats));
            showStep(3);
        }, 'json').fail(function () {
            showAlert('Falha na validação.');
        }).always(function () {
            setLoading($btn, false);
        });
    });

    $('#cc_btn_import').on('click', function () {
        hideAlert();
        var $btn = $(this);
        var payload = collectMapping();
        setLoading($btn, true);
        $.post(ajaxUrl({ uploader_action: 'import' }), $.extend({
            token: $('#cc_upload_token').val(),
            mapping: JSON.stringify(payload)
        }, collectDialOptions()), function (resp) {
            if (!resp || resp.status !== 'ok') {
                showAlert((resp && resp.message) ? resp.message : 'Erro na importação.');
                setLoading($btn, false);
                return;
            }
            window.location.href = resp.redirect;
        }, 'json').fail(function () {
            showAlert('Falha na importação.');
            setLoading($btn, false);
        });
    });

    $('#cc_btn_back1').on('click', function () { showStep(1); });
    $('#cc_btn_back2').on('click', function () { showStep(2); });

    function bindDialOptions() {
        $('#cc_add_ld_prefix, #cc_local_ddd').off('change.ccdial input.ccdial').on('change.ccdial input.ccdial', function () {
            refreshPreviewTable();
        });
    }

    $(function () {
        if ($('#cc-upload-wizard').length) {
            bindFileDrop();
            bindDialOptions();
            syncDialOptionsUi();
            $('input[name="save"]').hide();
            showStep(1);
        }
    });
})();
