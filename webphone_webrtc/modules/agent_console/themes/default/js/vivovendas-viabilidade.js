/**
 * Consulta de viabilidade Vivo Vendas via API local (localhost:3333).
 * Dados de endereço vêm exclusivamente do painel Informações (call_attributes).
 */
var VivoVendas = (function() {
    var API_BASE = 'http://localhost:3333';
    var FETCH_TIMEOUT_MS = 8000;
    var FEASIBILITY_TIMEOUT_MS = 90000;
    var SESSION_POLL_INTERVAL_MS = 2500;
    var SESSION_POLL_MAX_ATTEMPTS = 40;
    var ADDRESS_WATCH_INTERVAL_MS = 700;
    var ADDRESS_WATCH_MAX = 45;

    var userId = '';
    var apiAvailable = null;
    var sessionActive = false;
    var sessionCheckDone = false;
    var lastConsultKey = '';
    var pendingConsult = false;
    var dialogInitialized = false;
    var addressWatchTimer = null;
    var addressWatchAttempts = 0;
    var lastPanelDatos = null;
    var sessionPollTimer = null;
    var cachedSessionStatus = '';
    var sessionEnsurePromise = null;
    var sessionPollPromise = null;
    var connectRequested = false;
    var consultAfterSession = null;

    var SESSION_STATUS = {
        CONNECTED: 'CONNECTED',
        AWAITING_LOGIN: 'AWAITING_LOGIN',
        DISCONNECTED: 'DISCONNECTED',
        EXPIRED: 'EXPIRED'
    };

    function fetchLocal(path, options, timeoutMs) {
        var controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
        var timer = null;
        var opts = options || {};

        if (controller) {
            opts.signal = controller.signal;
        }

        var fetchPromise = fetch(API_BASE + path, opts);

        if (timeoutMs) {
            fetchPromise = Promise.race([
                fetchPromise,
                new Promise(function(_, reject) {
                    timer = setTimeout(function() {
                        if (controller) controller.abort();
                        reject(new Error('timeout'));
                    }, timeoutMs);
                })
            ]);
        }

        return fetchPromise
            .then(function(response) {
                if (timer) clearTimeout(timer);
                return response;
            })
            .catch(function(err) {
                if (timer) clearTimeout(timer);
                throw err;
            });
    }

    function parseJsonResponse(response) {
        return response.json().catch(function() { return null; });
    }

    function markApiAvailable() { apiAvailable = true; }
    function markApiUnavailable() { apiAvailable = false; }

    function shouldRun() {
        return !!userId && apiAvailable !== false;
    }

    /** Health check — só confirma que a API local está no ar. */
    function checkApiHealth() {
        if (apiAvailable === false) {
            return Promise.resolve(false);
        }

        return fetchLocal('/health', { method: 'GET' }, 2500)
            .then(function(response) {
                if (response.ok) {
                    markApiAvailable();
                    return true;
                }
                markApiUnavailable();
                return false;
            })
            .catch(function() {
                markApiUnavailable();
                return false;
            });
    }

    /** GET /api/sessions/{userId}/vivovendas */
    function fetchVivoSession() {
        return fetchLocal('/api/sessions/' + encodeURIComponent(userId) + '/vivovendas', {
            method: 'GET',
            headers: { 'Accept': 'application/json' }
        }, FETCH_TIMEOUT_MS)
            .then(function(response) {
                markApiAvailable();
                return parseJsonResponse(response);
            });
    }

    function getVivoSessionStatus(payload) {
        if (!payload || payload.success !== true || !payload.data) {
            return '';
        }
        return String(payload.data.status || '').toUpperCase();
    }

    function isVivoConnected(status) {
        return status === SESSION_STATUS.CONNECTED;
    }

    function applySessionStatus(status) {
        cachedSessionStatus = status || '';
        sessionActive = isVivoConnected(status);
        if (sessionActive) {
            connectRequested = false;
        }
        return sessionActive;
    }

    /** POST connect com force para abrir login Vivo Vendas. */
    function requestVivoConnect() {
        return fetchLocal('/api/sessions/' + encodeURIComponent(userId) + '/vivovendas/connect', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify({ force: true })
        }, FETCH_TIMEOUT_MS)
            .then(function(response) {
                markApiAvailable();
                return parseJsonResponse(response);
            });
    }

    function stopSessionPoll() {
        if (sessionPollTimer) {
            clearTimeout(sessionPollTimer);
            sessionPollTimer = null;
        }
    }

    function closeLoginDialog() {
        var $dlg = $('#cc-vivovendas-login-dialog');
        if (!$dlg.length || !dialogInitialized) return;
        try {
            if ($dlg.dialog('isOpen')) {
                $dlg.dialog('close');
            }
        } catch (e) { /* dialog pode não estar inicializado */ }
    }

    function pollUntilConnected(attempt) {
        attempt = attempt || 0;

        return new Promise(function(resolve) {
            if (attempt >= SESSION_POLL_MAX_ATTEMPTS) {
                resolve(false);
                return;
            }

            fetchVivoSession()
                .then(function(payload) {
                    var status = getVivoSessionStatus(payload);
                    applySessionStatus(status);

                    if (isVivoConnected(status)) {
                        closeLoginDialog();
                        resolve(true);
                        return;
                    }

                    if (status === SESSION_STATUS.AWAITING_LOGIN) {
                        sessionPollTimer = setTimeout(function() {
                            pollUntilConnected(attempt + 1).then(resolve);
                        }, SESSION_POLL_INTERVAL_MS);
                        return;
                    }

                    resolve(false);
                })
                .catch(function() {
                    resolve(false);
                });
        });
    }

    /** Uma única cadeia de polling por vez — evita GET em loop. */
    function getSessionPollPromise() {
        if (sessionActive && cachedSessionStatus === SESSION_STATUS.CONNECTED) {
            return Promise.resolve(true);
        }
        if (sessionPollPromise) {
            return sessionPollPromise;
        }

        sessionPollPromise = pollUntilConnected(0).finally(function() {
            sessionPollPromise = null;
        });

        return sessionPollPromise;
    }

    function waitForVivoSession() {
        if (sessionActive && cachedSessionStatus === SESSION_STATUS.CONNECTED) {
            return Promise.resolve(true);
        }
        if (sessionEnsurePromise) {
            return sessionEnsurePromise;
        }
        if (sessionPollPromise) {
            return sessionPollPromise;
        }
        if (cachedSessionStatus === SESSION_STATUS.AWAITING_LOGIN) {
            return getSessionPollPromise();
        }
        return Promise.resolve(false);
    }

    function doEnsureVivoSessionReady(options) {
        options = options || {};
        var interactive = options.interactive !== false;

        if (!userId) {
            return Promise.resolve(false);
        }

        if (sessionActive && cachedSessionStatus === SESSION_STATUS.CONNECTED) {
            return Promise.resolve(true);
        }

        if (sessionPollPromise) {
            if (interactive) {
                showAwaitingLoginDialog();
            }
            return sessionPollPromise;
        }

        if (cachedSessionStatus === SESSION_STATUS.AWAITING_LOGIN) {
            if (interactive) {
                showAwaitingLoginDialog();
            }
            return getSessionPollPromise();
        }

        return checkApiHealth().then(function(apiUp) {
            if (!apiUp) {
                return false;
            }

            return fetchVivoSession().then(function(payload) {
                var status = getVivoSessionStatus(payload);
                applySessionStatus(status);

                if (isVivoConnected(status)) {
                    closeLoginDialog();
                    return true;
                }

                if (status === SESSION_STATUS.AWAITING_LOGIN) {
                    if (interactive) {
                        showAwaitingLoginDialog();
                    }
                    return getSessionPollPromise();
                }

                if (status === SESSION_STATUS.DISCONNECTED || status === SESSION_STATUS.EXPIRED) {
                    if (connectRequested) {
                        if (interactive) {
                            showAwaitingLoginDialog();
                        }
                        return getSessionPollPromise();
                    }

                    connectRequested = true;
                    return requestVivoConnect().then(function() {
                        return fetchVivoSession();
                    }).then(function(payloadAfterConnect) {
                        var statusAfter = getVivoSessionStatus(payloadAfterConnect);
                        applySessionStatus(statusAfter);

                        if (isVivoConnected(statusAfter)) {
                            closeLoginDialog();
                            return true;
                        }

                        if (statusAfter === SESSION_STATUS.AWAITING_LOGIN) {
                            if (interactive) {
                                showAwaitingLoginDialog();
                            }
                            return getSessionPollPromise();
                        }

                        connectRequested = false;
                        return false;
                    });
                }

                return false;
            });
        });
    }

    /**
     * Garante sessão Vivo — uma execução por vez, connect só uma vez por ciclo.
     */
    function ensureVivoSessionReady(options) {
        if (sessionActive && cachedSessionStatus === SESSION_STATUS.CONNECTED) {
            return Promise.resolve(true);
        }

        if (sessionEnsurePromise) {
            return sessionEnsurePromise;
        }

        sessionEnsurePromise = doEnsureVivoSessionReady(options).finally(function() {
            sessionEnsurePromise = null;
        });

        return sessionEnsurePromise;
    }

    function releaseSession(options) {
        options = options || {};

        function resetLocalState() {
            sessionActive = false;
            cachedSessionStatus = SESSION_STATUS.DISCONNECTED;
            lastConsultKey = '';
            pendingConsult = false;
            connectRequested = false;
            sessionPollPromise = null;
            sessionEnsurePromise = null;
            consultAfterSession = null;
            stopSessionPoll();
            closeLoginDialog();
            if (options.resetCheck) {
                sessionCheckDone = false;
            }
        }

        if (!userId) {
            resetLocalState();
            return Promise.resolve(false);
        }

        if (apiAvailable === false) {
            resetLocalState();
            return Promise.resolve(true);
        }

        return fetchLocal('/api/sessions/' + encodeURIComponent(userId) + '/vivovendas/release-session', {
            method: 'POST',
            headers: { 'Accept': 'application/json' }
        }, 5000)
            .then(function() {
                resetLocalState();
                return true;
            })
            .catch(function() {
                resetLocalState();
                return false;
            });
    }

    function encerrarSessaoVivo() {
        var $btn = $('#btn_vivo_encerrar_sessao');
        $btn.button('disable');

        return releaseSession({ resetCheck: true }).then(function() {
            renderMessage(
                'Sessão encerrada',
                'Sessão Vivo Vendas encerrada. Na próxima consulta será feita uma nova conexão.',
                false
            );
        }).finally(function() {
            $btn.button('enable');
        });
    }

    function bindReleaseSessionButton() {
        var $btn = $('#btn_vivo_encerrar_sessao');
        if (!$btn.length) return;

        if (!$btn.hasClass('ui-button')) {
            $btn.button();
        }
        $btn.off('click.vivoRelease').on('click.vivoRelease', function() {
            encerrarSessaoVivo();
        });
    }

    function initDialog() {
        if (dialogInitialized || !$('#cc-vivovendas-login-dialog').length) return;

        $('#cc-vivovendas-login-dialog').dialog({
            autoOpen: false,
            modal: true,
            width: 460,
            resizable: false,
            closeOnEscape: true,
            buttons: [
                {
                    text: 'Tentar novamente',
                    click: function() {
                        startVivoConnectFlow();
                    }
                },
                {
                    text: 'Fechar',
                    click: function() { $(this).dialog('close'); }
                }
            ]
        });
        dialogInitialized = true;
    }

    function setDialogMessage(msg, isError) {
        $('#cc-vivovendas-login-message')
            .text(msg || '')
            .toggleClass('cc-vivovendas-login-error', !!isError);
    }

    function showAwaitingLoginDialog() {
        if (!shouldRun()) return;
        initDialog();
        setDialogMessage(
            'Aguardando login no Vivo Vendas. Conclua a autenticação na janela aberta no seu computador.',
            false
        );
        if (!$('#cc-vivovendas-login-dialog').dialog('isOpen')) {
            $('#cc-vivovendas-login-dialog').dialog('open');
        }
    }

    function onSessionReady() {
        sessionActive = true;
        cachedSessionStatus = SESSION_STATUS.CONNECTED;
        connectRequested = false;
        markApiAvailable();
        closeLoginDialog();

        if (consultAfterSession) {
            var fn = consultAfterSession;
            consultAfterSession = null;
            fn();
            return;
        }

        if (estadoCliente.calltype != null) {
            triggerConsult();
        }
    }

    function startVivoConnectFlow() {
        connectRequested = false;
        sessionPollPromise = null;
        setDialogMessage('Iniciando conexão com Vivo Vendas...', false);

        ensureVivoSessionReady({ interactive: true }).then(function(ready) {
            if (ready) {
                onSessionReady();
                return;
            }
            setDialogMessage('Não foi possível conectar ao Vivo Vendas. Tente novamente.', true);
        });
    }

    /** Verificação inicial ao abrir o console — não incomoda se já estiver CONNECTED. */
    function ensureSessionOnLogin() {
        if (sessionCheckDone || !userId) return;
        sessionCheckDone = true;

        ensureVivoSessionReady({ interactive: false }).then(function(ready) {
            if (ready) {
                sessionActive = true;
                cachedSessionStatus = SESSION_STATUS.CONNECTED;
                connectRequested = false;
            }
        });
    }

    function normalizeLabel(label) {
        return String(label || '')
            .toLowerCase()
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '');
    }

    function normalizeCep(value) {
        var text = toDisplayText(value);
        if (!text) return '';
        return text.replace(/\D/g, '').slice(0, 8);
    }

    function normalizeNumero(value) {
        var text = toDisplayText(value);
        if (!text) return '';
        return text.replace(/[^\dA-Za-z\-\/]/g, '').trim();
    }

    function labelMatches(label, patterns) {
        var n = normalizeLabel(label);
        for (var i = 0; i < patterns.length; i++) {
            if (n.indexOf(patterns[i]) !== -1) return true;
        }
        return false;
    }

    function extractNumeroFromLocalizacao(text) {
        var t = $.trim(text || '');
        if (!t) return '';

        var m = t.match(/(?:n[º°o\.]?\s*|numero\s*|,\s*)(\d+[a-zA-Z]?)(?:\s*[,;\-]|$)/i);
        if (m) return normalizeNumero(m[1]);

        var nums = t.match(/\b(\d{1,5}[a-zA-Z]?)\b/g);
        if (nums && nums.length) return normalizeNumero(nums[nums.length - 1]);

        return '';
    }

    /** Lê CEP e número somente do painel Informações (#issabel-callcenter-llamada-info). */
    function extractFromInfoPanel() {
        var result = { cep: '', numero: '', localizacao: '' };
        var $info = $('#issabel-callcenter-llamada-info');
        if (!$info.length) return result;

        $info.find('tr').each(function() {
            var $cells = $(this).find('td');
            if ($cells.length < 2) return;

            var label = $.trim($cells.eq(0).text()).replace(/:$/, '');
            var $valCell = $cells.eq(1);
            var value = $.trim($valCell.text());
            if (!value) {
                value = $.trim($valCell.find('a').text());
            }
            if (!value) return;

            if (!result.cep && labelMatches(label, ['cep'])) {
                result.cep = normalizeCep(value);
            }
            if (!result.numero && labelMatches(label, ['numero', 'nro', 'num imovel', 'numero imovel'])) {
                result.numero = normalizeNumero(value);
            }
            if (!result.localizacao && labelMatches(label, ['localizacao', 'localização', 'endereco', 'endereço', 'logradouro'])) {
                result.localizacao = value;
            }
        });

        if (!result.cep && result.localizacao) {
            var cepMatch = result.localizacao.match(/\b(\d{5})-?(\d{3})\b/);
            if (cepMatch) result.cep = cepMatch[1] + cepMatch[2];
        }

        if (!result.numero && result.localizacao) {
            result.numero = extractNumeroFromLocalizacao(result.localizacao);
        }

        if (!result.cep) {
            var text = $info.text();
            var globalCep = text.match(/\b(\d{5})-?(\d{3})\b/);
            if (globalCep) result.cep = globalCep[1] + globalCep[2];
        }

        return result;
    }

    function resolveAddress(datos) {
        var cep = '';
        var numero = '';

        if (datos) {
            cep = normalizeCep(datos.vivo_cep || '');
            numero = normalizeNumero(datos.vivo_numero || '');
        }

        if (!cep || !numero) {
            var fromInfo = extractFromInfoPanel();
            if (!cep) cep = fromInfo.cep;
            if (!numero) numero = fromInfo.numero;
        }

        return { cep: cep, numero: numero };
    }

    function ensureViabilidadeSlot() {
        var $form = $('#issabel-callcenter-llamada-form');
        if (!$form.length) return null;

        var $slot = $form.find('#cc-viabilidade-slot');
        if (!$slot.length) {
            $form.empty().append('<div id="cc-viabilidade-slot" class="cc-viabilidade-slot"></div>');
            $slot = $form.find('#cc-viabilidade-slot');
        }
        return $slot;
    }

    function toDisplayText(value) {
        if (value === null || value === undefined) return '';
        if (typeof value === 'string') return value;
        if (typeof value === 'number' || typeof value === 'boolean') return String(value);
        if (Array.isArray(value)) {
            return value.map(toDisplayText).filter(function(item) { return item !== ''; }).join(', ');
        }
        if (typeof value === 'object') {
            var keys = ['message', 'mensagem', 'text', 'texto', 'detail', 'detalhe', 'description', 'descricao', 'value'];
            for (var i = 0; i < keys.length; i++) {
                if (typeof value[keys[i]] === 'string' && value[keys[i]]) {
                    return value[keys[i]];
                }
            }
            if (typeof value.endereco === 'string') return value.endereco;
            return '';
        }
        return String(value);
    }

    function extractApiErrorMessage(payload) {
        if (!payload) return '';

        var direct = toDisplayText(payload.message);
        if (direct) return direct;

        if (payload.error && typeof payload.error === 'object') {
            var code = payload.error.code ? String(payload.error.code) : '';
            var errMsg = toDisplayText(payload.error.message || payload.error);

            if (code === 'FLOW_NOT_MAPPED') {
                return 'Fluxo de viabilidade não está mapeado na API local. '
                    + 'O administrador precisa gravar o fluxo search_feasibility no serviço Vivo (localhost:3333).';
            }

            if (code && errMsg) return '[' + code + '] ' + errMsg;
            if (errMsg) return errMsg;
            if (code) return code;
        }

        return toDisplayText(payload.error || payload.data);
    }

    function escapeHtml(text) {
        return $('<div/>').text(toDisplayText(text)).html();
    }

    function extractCoberturaCampo(text, label) {
        if (!text) return '';
        var escaped = label.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        var match = String(text).match(new RegExp(escaped + ':\\s*([^;\\n]+)', 'i'));
        return match ? match[1].replace(/\s+/g, ' ').trim() : '';
    }

    function extractCoberturaHighlights(text) {
        return {
            armario: extractCoberturaCampo(text, 'Armário') || extractCoberturaCampo(text, 'Armario'),
            caixa: extractCoberturaCampo(text, 'Caixa'),
            centralPrimaria: extractCoberturaCampo(text, 'Central Primária') || extractCoberturaCampo(text, 'Central Primaria'),
            tecnologiaTv: extractCoberturaCampo(text, 'Tecnologia de TV'),
            cidade: extractCoberturaCampo(text, 'Cidade'),
            velMaxArmario: extractCoberturaCampo(text, 'Velocidade Máxima do armário')
                || extractCoberturaCampo(text, 'Velocidade Maxima do armario')
        };
    }

    function parseCoberturaSections(text) {
        if (!text) return [];

        var sections = [];
        var current = { title: 'Resumo', items: [] };
        var knownSections = {
            'linha telefônica': 'Linha Telefônica',
            'linha telefonica': 'Linha Telefônica',
            'banda larga': 'Banda Larga',
            'endereço': 'Endereço',
            'endereco': 'Endereço'
        };

        String(text).split('\n').forEach(function(rawLine) {
            var line = rawLine.trim();
            if (!line || /^Mensagem\s*:/i.test(line)) return;

            var cleaned = line.replace(/^-+\s*/, '').replace(/;+\s*$/, '').trim();
            if (!cleaned) return;

            var sectionTitle = knownSections[cleaned.toLowerCase()];
            if (sectionTitle) {
                if (current.items.length) sections.push(current);
                current = { title: sectionTitle, items: [] };
                return;
            }

            current.items.push(cleaned);
        });

        if (current.items.length) sections.push(current);
        return sections;
    }

    function renderCoberturaHtml(text) {
        if (!text) return '';

        var sections = parseCoberturaSections(text);
        if (!sections.length) {
            return '<div class="cc-viabilidade-cobertura">'
                + escapeHtml(text).replace(/;\n/g, '<br>').replace(/;\s*/g, '<br>').replace(/\n/g, '<br>')
                + '</div>';
        }

        var html = '<div class="cc-viabilidade-cobertura cc-viabilidade-cobertura-structured">';
        for (var i = 0; i < sections.length; i++) {
            var section = sections[i];
            html += '<div class="cc-viabilidade-cobertura-section">';
            html += '<h5 class="cc-viabilidade-cobertura-section-title">' + escapeHtml(section.title) + '</h5>';
            html += '<ul class="cc-viabilidade-cobertura-list">';
            for (var j = 0; j < section.items.length; j++) {
                html += '<li>' + escapeHtml(section.items[j]) + '</li>';
            }
            html += '</ul></div>';
        }
        html += '</div>';
        return html;
    }

    function renderSlotContent(html) {
        var $slot = ensureViabilidadeSlot();
        if ($slot) $slot.html(html);
    }

    function renderPlaceholder(msg) {
        renderSlotContent(
            '<div class="cc-viabilidade-panel cc-viabilidade-placeholder-panel">'
            + '<p class="cc-viabilidade-hint">' + escapeHtml(msg) + '</p>'
            + '</div>'
        );
    }

    function renderLoading(cep, numero) {
        renderSlotContent(
            '<div id="cc-viabilidade-vivo" class="cc-viabilidade-panel cc-viabilidade-loading">'
            + '<div class="cc-viabilidade-header">'
            + '<span class="cc-viabilidade-title">Viabilidade Vivo</span>'
            + '<span class="cc-viabilidade-badge cc-viabilidade-badge-loading">Consultando...</span>'
            + '</div>'
            + '<p class="cc-viabilidade-hint">Consultando CEP <b>' + escapeHtml(cep) + '</b>, nº <b>' + escapeHtml(numero) + '</b>... A consulta pode levar até 1 minuto.</p>'
            + '</div>'
        );
    }

    function renderMessage(title, message, isError) {
        var badgeClass = isError ? 'cc-viabilidade-badge-fail' : 'cc-viabilidade-badge-loading';
        renderSlotContent(
            '<div id="cc-viabilidade-vivo" class="cc-viabilidade-panel">'
            + '<div class="cc-viabilidade-header">'
            + '<span class="cc-viabilidade-title">Viabilidade Vivo</span>'
            + '<span class="cc-viabilidade-badge ' + badgeClass + '">' + escapeHtml(title) + '</span>'
            + '</div>'
            + '<p class="cc-viabilidade-mensagem">' + escapeHtml(message) + '</p>'
            + '</div>'
        );
    }

    function renderResult(data) {
        if (!data) return;

        if (data.data && typeof data.data === 'object' && data.cep == null && data.data.cep != null) {
            data = data.data;
        }

        var viavel = !!data.viavel;
        var badgeClass = viavel ? 'cc-viabilidade-badge-ok' : 'cc-viabilidade-badge-fail';
        var badgeText = viavel ? 'Viável' : 'Não viável';
        var endereco = data.enderecoSelecionado || (data.enderecos && data.enderecos[0]) || {};
        var campos = data.campos || {};
        var cobertura = toDisplayText(data.cobertura || campos['Cobertura'] || '');
        var coberturaInfo = extractCoberturaHighlights(cobertura);

        var rows = [
            ['CEP', toDisplayText(data.cep)],
            ['Número', toDisplayText(data.numero)],
            ['Endereço', toDisplayText(campos['Endereço'] || endereco.endereco)],
            ['Disponibilidade', toDisplayText(campos['Disponibilidade'] || endereco.disponibilidade || data.detalhe)],
            ['Intervalo números', toDisplayText(endereco.intervaloNumeros)],
            ['Tecnologia', toDisplayText(campos['Tecnologia Acesso'] || endereco.tecnologia)],
            ['Bairro', toDisplayText(campos['Bairro'] || endereco.bairro)],
            ['Cidade', coberturaInfo.cidade],
            ['Armário', coberturaInfo.armario],
            ['Caixa', coberturaInfo.caixa],
            ['Central primária', coberturaInfo.centralPrimaria],
            ['Vel. máx. armário', coberturaInfo.velMaxArmario],
            ['Tecnologia TV', coberturaInfo.tecnologiaTv],
            ['CNL', toDisplayText(endereco.cnl)],
            ['Código CNL', toDisplayText(endereco.codigoCnl)]
        ];

        var rowsHtml = '';
        for (var i = 0; i < rows.length; i++) {
            if (!rows[i][1]) continue;
            rowsHtml += '<tr><td>' + escapeHtml(rows[i][0]) + '</td><td>' + escapeHtml(rows[i][1]) + '</td></tr>';
        }

        var coberturaHtml = cobertura
            ? '<div class="cc-viabilidade-cobertura-block">'
              + '<h4 class="cc-viabilidade-cobertura-title">Detalhes de cobertura</h4>'
              + renderCoberturaHtml(cobertura)
              + '</div>'
            : '';

        renderSlotContent(
            '<div id="cc-viabilidade-vivo" class="cc-viabilidade-panel">'
            + '<div class="cc-viabilidade-header">'
            + '<span class="cc-viabilidade-title">Viabilidade Vivo</span>'
            + '<span class="cc-viabilidade-badge ' + badgeClass + '">' + badgeText + '</span>'
            + '</div>'
            + '<p class="cc-viabilidade-mensagem">' + escapeHtml(toDisplayText(data.mensagem) || (viavel ? 'Endereço disponível.' : 'Endereço sem viabilidade.')) + '</p>'
            + '<table class="cc-viabilidade-table"><tbody>' + rowsHtml + '</tbody></table>'
            + coberturaHtml
            + '</div>'
        );
    }

    function clearViabilidadePanel() {
        stopAddressWatch();
        lastConsultKey = '';
        pendingConsult = false;
        var $form = $('#issabel-callcenter-llamada-form');
        if ($form.length) $form.empty();
    }

    function consultarViabilidade(cep, numero) {
        if (!userId || pendingConsult) return;

        if (apiAvailable === false) return;

        var consultKey = userId + '|' + cep + '|' + numero + '|' + (estadoCliente.call_seq || estadoCliente.callid || '');
        if (consultKey === lastConsultKey) return;

        function runConsult() {
            pendingConsult = true;
            renderLoading(cep, numero);

            fetchLocal('/api/consultas/sfa/search_feasibility', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({ userId: String(userId), cep: String(cep), numero: String(numero) })
            }, FEASIBILITY_TIMEOUT_MS)
                .then(function(response) {
                    markApiAvailable();
                    return parseJsonResponse(response).then(function(payload) {
                        return { payload: payload, httpOk: response.ok };
                    });
                })
                .then(function(result) {
                    pendingConsult = false;
                    var payload = result.payload;

                    if (payload && payload.success === true && payload.data) {
                        lastConsultKey = consultKey;
                        stopAddressWatch();
                        renderResult(payload.data);
                        return;
                    }

                    var errMsg = extractApiErrorMessage(payload)
                        || 'Não foi possível consultar a viabilidade para este endereço.';
                    var errTitle = (payload && payload.error && payload.error.code)
                        ? 'Erro na consulta'
                        : 'Sem resultado';
                    renderMessage(errTitle, errMsg, true);
                })
                .catch(function(err) {
                    pendingConsult = false;
                    if (apiAvailable === false) {
                        return;
                    }
                    if (err && err.message === 'timeout') {
                        renderMessage(
                            'Tempo esgotado',
                            'A consulta de viabilidade demorou mais de 90 segundos. Tente novamente.',
                            true
                        );
                        return;
                    }
                    renderMessage(
                        'Indisponível',
                        'Não foi possível concluir a consulta na API local (localhost:3333).',
                        true
                    );
                });
        }

        // Já conectado — consulta direto.
        if (sessionActive && cachedSessionStatus === SESSION_STATUS.CONNECTED) {
            runConsult();
            return;
        }

        // Sessão em andamento — aguarda a mesma promise, sem novo GET.
        if (sessionEnsurePromise || sessionPollPromise || cachedSessionStatus === SESSION_STATUS.AWAITING_LOGIN) {
            renderMessage('Aguardando login', 'Conclua o login no Vivo Vendas para consultar a viabilidade.', false);
            consultAfterSession = runConsult;
            waitForVivoSession().then(function(ready) {
                if (!ready) return;
                sessionActive = true;
                cachedSessionStatus = SESSION_STATUS.CONNECTED;
                var fn = consultAfterSession;
                consultAfterSession = null;
                if (fn) fn();
            });
            return;
        }

        consultAfterSession = runConsult;
        ensureVivoSessionReady({ interactive: true }).then(function(ready) {
            consultAfterSession = null;
            if (ready) {
                sessionActive = true;
                cachedSessionStatus = SESSION_STATUS.CONNECTED;
                closeLoginDialog();
                runConsult();
                return;
            }

            if (cachedSessionStatus === SESSION_STATUS.AWAITING_LOGIN) {
                renderMessage('Aguardando login', 'Conclua o login no Vivo Vendas para consultar a viabilidade.', false);
                return;
            }

            renderMessage('Sessão necessária', 'Não foi possível conectar ao Vivo Vendas para consultar a viabilidade.', true);
        });
    }

    function stopAddressWatch() {
        if (addressWatchTimer) clearTimeout(addressWatchTimer);
        addressWatchTimer = null;
        addressWatchAttempts = 0;
    }

    function scheduleAddressWatch() {
        stopAddressWatch();
        if (estadoCliente.calltype == null) return;
        addressWatchAttempts = 0;
        tickAddressWatch();
    }

    function tickAddressWatch() {
        if (estadoCliente.calltype == null || addressWatchAttempts >= ADDRESS_WATCH_MAX) {
            stopAddressWatch();
            if (addressWatchAttempts >= ADDRESS_WATCH_MAX && !lastConsultKey) {
                renderMessage('Dados incompletos', 'CEP ou número não encontrados em Informações. Verifique os dados do cliente.', true);
            }
            return;
        }

        addressWatchAttempts++;

        var address = resolveAddress(lastPanelDatos);
        if (!address.cep || !address.numero) {
            renderPlaceholder('Aguardando CEP e número em Informações...');
            addressWatchTimer = setTimeout(tickAddressWatch, 2000);
            return;
        }

        if (lastConsultKey || pendingConsult) {
            stopAddressWatch();
            return;
        }

        // Só dispara consulta uma vez; sessão é tratada dentro de consultarViabilidade.
        if (!sessionEnsurePromise && !sessionPollPromise) {
            consultarViabilidade(address.cep, address.numero);
        }

        if (lastConsultKey) {
            stopAddressWatch();
            return;
        }

        addressWatchTimer = setTimeout(tickAddressWatch, 5000);
    }

    function triggerConsult() {
        if (!userId) return;

        var address = resolveAddress(lastPanelDatos);
        if (!address.cep || !address.numero) {
            if (estadoCliente.calltype != null) {
                renderPlaceholder('Aguardando CEP e número em Informações...');
            }
            return;
        }

        consultarViabilidade(address.cep, address.numero);
    }

    function onCallPanelUpdated(datos) {
        lastPanelDatos = datos || null;
        ensureViabilidadeSlot();

        if (estadoCliente.calltype == null) return;

        markApiAvailable();
        scheduleAddressWatch();
    }

    function prepareFormArea() {
        ensureViabilidadeSlot();
        renderPlaceholder('Aguardando chamada...');
    }

    function init(agentExtension) {
        userId = String(agentExtension || '').replace(/\D/g, '');
        if (!userId) {
            return;
        }

        prepareFormArea();
        bindReleaseSessionButton();
        setTimeout(ensureSessionOnLogin, 600);

        if (estadoCliente.calltype != null) {
            setTimeout(function() { scheduleAddressWatch(); }, 1200);
        }
    }

    function onAgentLogout() {
        releaseSession({ resetCheck: true });
        stopAddressWatch();
    }

    function onCallEnded() {
        clearViabilidadePanel();
        lastPanelDatos = null;
    }

    return {
        init: init,
        prepareFormArea: prepareFormArea,
        onCallPanelUpdated: onCallPanelUpdated,
        onAgentLogout: onAgentLogout,
        onCallEnded: onCallEnded,
        releaseSession: releaseSession,
        encerrarSessaoVivo: encerrarSessaoVivo
    };
})();
