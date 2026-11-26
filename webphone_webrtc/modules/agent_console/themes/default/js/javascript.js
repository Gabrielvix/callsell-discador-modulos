var module_name = 'agent_console';
var AGENT_CONSOLE_JS_VERSION = '20260721a';
var agentConsolePolling = true;
var checkStatusXhr = null;
var checkStatusTimer = null;

// Variables de mensajes internacionalizados
var schedule_call_error_msg_missing_date = '';

/* El siguiente objeto es el estado de la interfaz del CallCenter. Al comparar
 * este objeto con los cambios de estado producto de eventos del ECCP, se
 * consigue detectar los cambios requeridos a la interfaz sin tener que recurrir
 * a llamadas repetidas al servidor.
 * Este objeto se inicializa en initialize_client_state() */
var estadoCliente =
{
	onhold:		false,	// VERDADERO si el sistema está en hold
	break_id:	null,	// Si != null, el ID del break en que está el agente
	calltype:	null,	// Si != null, tipo de llamada incoming/outgoing
	campaign_id:null,	// ID de la campaña a que pertenece la llamada atendida
	callid:		null,	// Si != null, ID de llamada que se está atendiendo
	callnumber:	null,	// Teléfono de la llamada activa (necesario cuando callid=0)
	linkstart:	null,	// Inicio del enlace (distingue llamadas entrantes sucesivas)
	remote_channel: null, // Canal remoto Asterisk (distingue chamadas com callid=0)
	uniqueid:	null,	// uniqueid Asterisk da chamada ativa
	call_seq:	null,	// Sequência da chamada ativa (servidor)
	panel_loaded: false, // Painel HTML já carregado para call_seq atual

	// Por ahora sólo se modela si se espera o no una llamada manual
	waitingcall: false
};

/* Al cargar la página, o al recibir un evento AJAX, si timer_seconds tiene un
 * valor distinto de null, se inicia fechaInicio a la fecha y hora actual menos
 * el valor en segundos indicado por timer_seconds. En cualquier momento futuro,
 * el valor correcto del contador es la fecha actual menos la almacenada en
 * fechaInicio. */
var fechaInicio = null;
var timer = null;

// Objeto EventSource, si está soportado por el navegador
var evtSource = null;

// Copia del URL a cargar al agregar la nueva cejilla
var jqueryui_tabs_use_refresh = true;
var externalurl = null;
var externalurl2 = null;
var externalurl3 = null;
var externalurl_title = null;
var webphoneDrawerOpen = false;
var webphoneIncomingCall = false;
var webphoneMessageListenerBound = false;
var webphoneLastStatus = 'start';
var contactSearchI18n = {};
var contactSearchCampaignIds = [];
var dispositionCatalog = [];
var endedOutgoingCall = null;
var dispositionDialogOpen = false;
var dispositionAllowClose = false;
var dispositionSaving = false;
var dispositionedCallIds = {};
var activeOutgoingCallSnapshot = null;
var dispositionEnsureTimer = null;
var refreshCallPanelTimer = null;
var refreshCallPanelAttempts = 0;
var syncPendingCall = false;
var REFRESH_CALL_PANEL_MAX_ATTEMPTS = 25;
var vivoViabilidadeEnabled = false;

function isVivoViabilidadeAtiva()
{
	return vivoViabilidadeEnabled && typeof VivoVendas !== 'undefined';
}

$(document).ready(function() {
    $('#issabel-callcenter-error-message').hide();
    $('#issabel-callcenter-info-message').hide();
    $('#issabel-callcenter-agendar-llamada-error-message').hide();

    if($('#onlycallback').val()==0) {
        $('#label_extension_callback').hide();
        $('#input_extension_callback').hide();
        $('#label_password_callback').hide();
        $('#input_password_callback').hide();
    } else {
        $('#input_callback').prop('checked', true);

	$('#input_extension').hide();
	$('#input_agent_user').hide();
	$('#label_extension').hide();
	$('#label_agent_user').hide();
	$('#callbackcheck').hide();
    }

    $('#btn_hangup').button();
    $('#btn_togglebreak').button();
    $('#btn_transfer').button();
    $('#btn_vtigercrm').button();
    $('#btn_logout').button();
    $('#btn_confirmar_contacto').button();
    $('#btn_confirmar_contacto').click(do_confirm_contact);
    $('#btn_agendar_llamada').button();
    $('#schedule_same_agent').button();
    $('#schedule_radio').buttonset();
    $('#transfer_type_radio').buttonset();
    $('#btn_guardar_formularios').button();
    $('#schedule_date').hide();
    $('#issabel-callcenter-cejillas-contenido').tabs({
        // Este evento sólo se dispara para jQueryUI < 1.9.0
        add:    function (event, ui) {
            if (externalurl != null)
                $(ui.panel).append("<iframe scrolling=\"auto\" height=\"450\" frameborder=\"0\" width=\"100%\" src=\"" + externalurl + "\" />");
            externalurl = null;
            if (externalurl2 != null)
                $(ui.panel).append("<iframe scrolling=\"auto\" height=\"450\" frameborder=\"0\" width=\"100%\" src=\"" + externalurl2 + "\" />");
            externalurl2 = null;
            if (externalurl3 != null)
                $(ui.panel).append("<iframe scrolling=\"auto\" height=\"450\" frameborder=\"0\" width=\"100%\" src=\"" + externalurl3 + "\" />");
            externalurl3 = null;
        }
    });

    // Verificar versión de jQueryUI para manejo de tabs
    // map() sobre Array no existe en IE8
    //var curr_uiversion = t_curr_uiversion.map(function(x) { return parseInt(x); });
    var curr_uiversion = [];
    var t_curr_uiversion = $.ui.version.split('.');
    for (var i = 0; i < t_curr_uiversion.length; i++) curr_uiversion[i] = parseInt(t_curr_uiversion[i]);
    var min_uiversion = [1,9,0];
    while (curr_uiversion.length > min_uiversion.length) min_uiversion.push(0);
    while (curr_uiversion.length < min_uiversion.length) curr_uiversion.push(0);
    while (curr_uiversion.length > 0) {
        var a = curr_uiversion.shift();
        var b = min_uiversion.shift();
        if (a > b) {
            jqueryui_tabs_use_refresh = true;
            break;
        }
        if (a < b) {
            jqueryui_tabs_use_refresh = false;
            break;
        }
    }

    if ($('#issabel-callcenter-llamada-paneles').length > 0) {
        $('#issabel-callcenter-llamada-paneles').layout({
            fxName: 'none',
            west: {
                size: 460,
                minSize: 380
            }
        });
        $('#issabel-callcenter-llamada-paneles-izq').layout({
            fxName: 'none',
            south: {
                size: 220,
                minSize: 180
            }
        });
    }

    // Operaciones que deben de repetirse al obtener formulario vía AJAX
    apply_form_styles();

    $('#submit_agent_login').click(do_login);
    $('#btn_logout').click(do_logout);
    $('#btn_hangup').click(do_hangup);

    // El siguiente código se ejecuta al hacer click en el botón de break
    $('#btn_togglebreak').click(function() {
    	normalizar_overlays_jquery_ui();
    	if ($('#btn_togglebreak').hasClass('issabel-callcenter-boton-unbreak')) {
    		do_unbreak();
    	} else {
    		$('#issabel-callcenter-seleccion-break').dialog('open');
    	}
    });

    // Botón para guardar formularios
    $('#btn_guardar_formularios').click(do_save_forms);

    $('#btn_transfer').click(function() {
    	normalizar_overlays_jquery_ui();
		$('#issabel-callcenter-seleccion-transfer').dialog('open');
    });
    $('#btn_agendar_llamada').click(function() {
    	normalizar_overlays_jquery_ui();
		$('#issabel-callcenter-agendar-llamada').dialog('open');
    });

    setup_webphone_drawer();

    // El siguiente código se ejecuta al presionar el botón de VTiger
    $('#btn_vtigercrm').click(function() {
    	window.open("/vtigercrm/","vtigercrm");
    });

    var fechasAgenda = $('#schedule_date_start, #schedule_date_end').datepicker({
    	minDate:		0,
    	showOn:			'both',
    	buttonImage:	'images/calendar.gif',
    	buttonImageOnly: true,
    	showButtonPanel: true,
    	dateFormat:		'yy-mm-dd',
    	onSelect:		function (selectedDate) {
    		// Al seleccionar la fecha en un calendario, el otro se restringe
    		var option = (this.id == "schedule_date_start") ? "minDate" : "maxDate",
				instance = $( this ).data( "datepicker" ),
				date = $.datepicker.parseDate(
						instance.settings.dateFormat ||
						$.datepicker._defaults.dateFormat,
						selectedDate, instance.settings );
    		fechasAgenda.not( this ).datepicker( "option", option, date );
    	}
    });
    $('#schedule_type_campaign_end').change(function() {
    	$('#schedule_date').hide();
    });
    $('#schedule_type_bydate').change(function() {
    	$('#schedule_date').show();
    });

    $('#input_callback').click(function() {
		var $this = $(this);
		// $this will contain a reference to the checkbox
		if ($this.is(':checked')) {
		    $('#input_extension').hide();
		    $('#input_agent_user').hide();
		    $('#label_extension').hide();
		    $('#label_agent_user').hide();

		    $('#label_extension_callback').show();
		    $('#input_extension_callback').show();
		    $('#label_password_callback').show();
		    $('#input_password_callback').show();

		} else {
		    $('#input_extension').show();
		    $('#input_agent_user').show();
		    $('#label_extension').show();
		    $('#label_agent_user').show();

		    $('#label_extension_callback').hide();
		    $('#input_extension_callback').hide();
		    $('#label_password_callback').hide();
		    $('#input_password_callback').hide();
		}
    });
});

function setup_webphone_drawer()
{
    if (!$('#webphone-drawer').length || !$('#webphone-fab').length) {
        return;
    }

    $('#webphone-fab').on('click', function () {
        toggle_webphone_drawer();
    });

    $('#webphone-close').on('click', function () {
        close_webphone_drawer();
    });

    $(document).on('keydown', function (event) {
        if (event.key === 'Escape' || event.keyCode === 27) {
            close_webphone_drawer();
        }
    });

    bind_webphone_iframe_messages();
}

function toggle_webphone_drawer(forceOpen)
{
    var shouldOpen = (typeof forceOpen === 'boolean') ? forceOpen : !webphoneDrawerOpen;

    if (shouldOpen) {
        open_webphone_drawer();
    } else {
        close_webphone_drawer();
    }
}

function open_webphone_drawer()
{
    if (!$('#webphone-drawer').length) return;

    webphoneDrawerOpen = true;
    $('#webphone-drawer').removeClass('webphone-drawer-closed');
    $('#webphone-fab').attr('aria-expanded', 'true');
}

function close_webphone_drawer()
{
    if (!$('#webphone-drawer').length) return;

    webphoneDrawerOpen = false;
    $('#webphone-drawer').addClass('webphone-drawer-closed');
    $('#webphone-fab').attr('aria-expanded', 'false');
}

function set_webphone_incoming_state(isIncoming)
{
    webphoneIncomingCall = !!isIncoming;
    $('#webphone-fab').toggleClass('webphone-ringing', webphoneIncomingCall);
}

function bind_webphone_iframe_messages()
{
    if (webphoneMessageListenerBound) return;

    window.addEventListener('message', function(event) {
        if (event.origin !== window.location.origin) return;
        if (!event.data || event.data.type !== 'webphone-status') return;

        var payloadStatus = event.data.status || '';
        var previousStatus = webphoneLastStatus;
        webphoneLastStatus = payloadStatus;
        var isIncoming = payloadStatus === 'incoming';

        if (isIncoming) {
            set_webphone_incoming_state(true);
            open_webphone_drawer();
            return;
        }

        if (payloadStatus === 'calling') {
            set_webphone_incoming_state(false);
            if (!painel_dom_tem_conteudo()) {
                syncPendingCall = true;
                schedule_refresh_call_panel(400);
            }
            return;
        }

        if (payloadStatus === 'start') {
            set_webphone_incoming_state(false);
            if (previousStatus === 'calling' || estadoCliente.calltype === 'outgoing') {
                processar_encerramento_chamada_saida(activeOutgoingCallSnapshot);
                ensure_disposition_dialog();
            }
            if (!painel_dom_tem_conteudo() && estadoCliente.calltype != null) {
                syncPendingCall = true;
                schedule_refresh_call_panel(800);
            }
            return;
        }

        if (payloadStatus === 'fail') {
            set_webphone_incoming_state(false);
        }
    });

    webphoneMessageListenerBound = true;
}

$(window).unload(function() {
	if (evtSource != null) {
		evtSource.close();
		evtSource = null;
	}
});

function apply_form_styles()
{
    $('#issabel-callcenter-cejillas-formulario').tabs();
    $('.issabel-callcenter-field-date').datepicker({
    	showOn:			'both',
    	buttonImage:	'images/calendar.gif',
    	buttonImageOnly: true,
    	showButtonPanel: true,
    	changeMonth:	true,
    	changeYear:		true,
    	dateFormat:		'yy-mm-dd'
    });
}

// Inicializar estado del cliente al refrescar la página
function initialize_client_state(nuevoEstado)
{
	estadoCliente.onhold = nuevoEstado.onhold;
	estadoCliente.break_id = nuevoEstado.break_id;
	estadoCliente.calltype = nuevoEstado.calltype;
	estadoCliente.campaign_id = nuevoEstado.campaign_id;
	estadoCliente.callid = nuevoEstado.callid;
	estadoCliente.callnumber = nuevoEstado.callnumber || null;
	estadoCliente.linkstart = nuevoEstado.linkstart || null;
	estadoCliente.remote_channel = nuevoEstado.remote_channel || null;
	estadoCliente.uniqueid = nuevoEstado.uniqueid || null;
	estadoCliente.call_seq = nuevoEstado.call_seq || null;
	estadoCliente.panel_loaded = !!nuevoEstado.panel_loaded;
	estadoCliente.waitingcall = nuevoEstado.waitingcall;
	vivoViabilidadeEnabled = !!nuevoEstado.vivo_viabilidade_enabled;
	if (nuevoEstado.search_campaign_ids) {
		contactSearchCampaignIds = nuevoEstado.search_campaign_ids;
	}

	// Lanzar el callback que actualiza el estado de la llamada
    setTimeout(do_checkstatus, 1);

    iniciar_cronometro((nuevoEstado.timer_seconds !== '') ? nuevoEstado.timer_seconds : null);
    abrir_url_externo3(nuevoEstado.urlopentype3, nuevoEstado.url3, nuevoEstado.urldescription3);
    abrir_url_externo2(nuevoEstado.urlopentype2, nuevoEstado.url2, nuevoEstado.urldescription2);
    abrir_url_externo(nuevoEstado.urlopentype, nuevoEstado.url, nuevoEstado.urldescription);

    if (isVivoViabilidadeAtiva() && nuevoEstado.agent_extension) {
        VivoVendas.init(nuevoEstado.agent_extension);
    }
}

// Inicializar el cronómetro con el valor de segundos indicado
function iniciar_cronometro(timer_seconds)
{
	// Anular el estado anterior
	if (timer != null) {
		clearTimeout(timer);
		timer = null;
	}
	fechaInicio = null;
	$('#issabel-callcenter-cronometro').text('00:00:00');

	// Iniciar el estado nuevo, si es válido
	if (timer_seconds != null) {
		fechaInicio = new Date();
		fechaInicio.setTime(fechaInicio.getTime() - timer_seconds * 1000);
		timer = setTimeout(actualizar_cronometro, 1);
	}
}

// Cada 500 ms se llama a esta función para actualizar el cronómetro
function actualizar_cronometro()
{
	var fechaDiff = new Date();
	var msec = fechaDiff.getTime() - fechaInicio.getTime();
	var tiempo = [0, 0, 0];
	tiempo[0] = (msec - (msec % 1000)) / 1000;
	tiempo[1] = (tiempo[0] - (tiempo[0] % 60)) / 60;
	tiempo[0] %= 60;
	tiempo[2] = (tiempo[1] - (tiempo[1] % 60)) / 60;
	tiempo[1] %= 60;
	var i = 0;
	for (i = 0; i < 3; i++) { if (tiempo[i] <= 9) tiempo[i] = "0" + tiempo[i]; }
	$('#issabel-callcenter-cronometro').text(tiempo[2] + ':' + tiempo[1] + ':' + tiempo[0]);
	timer = setTimeout(actualizar_cronometro, 500);
}

// El siguiente código aplica estilos de jQueryUI
function apply_ui_styles(uidata)
{
    if (uidata.no_call) {
        // Modo fail-safe: manter ações críticas disponíveis para evitar agente preso em chamada.
        $('#btn_hangup').button('enable');
        $('#btn_transfer').button('enable');

        /* Esta llamada generalmente se realiza cuando el agente recién carga
         * la consola y no ha recibido una llamada todavía. Se debe de modificar
         * si se requiere que el agente recargue frecuentemente la consola y
         * preserve el hecho de que atendió previamente una llamada en la misma
         * sesión. */
        $('#btn_agendar_llamada').button('disable');
    }
    if (!uidata.can_confirm_contact) {
    	$('#btn_confirmar_contacto').button('disable');
    }
    if (!uidata.can_save_formdata) {
        $('#btn_guardar_formularios').button('disable');
    }
    if (uidata.vivo_viabilidade_enabled) {
        vivoViabilidadeEnabled = true;
        $('#btn_guardar_formularios').hide();
        if ($('#btn_vivo_encerrar_sessao').length) {
            $('#btn_vivo_encerrar_sessao').button();
        }
    }
    schedule_call_error_msg_missing_date = uidata.schedule_call_error_msg_missing_date;
    $('#issabel-callcenter-seleccion-break').dialog({
        autoOpen: false,
        width: 300,
        height: 150,
        modal: true,
        buttons: [
            {
                text: uidata['break_commit'],
                click: function() { do_break(); $(this).dialog('close'); }
            },
            {
                text: uidata['break_dismiss'],
                click: function() { $(this).dialog('close'); }
            }
        ]
    });
    $('#issabel-callcenter-seleccion-transfer').dialog({
        autoOpen: false,
        width: 400,
        height: 200,
        modal: true,
        buttons: [
            {
                text: uidata['transfer_commit'],
                click: function() { do_transfer(); $(this).dialog('close'); }
            },
            {
                text: uidata['transfer_dismiss'],
                click: function() { $(this).dialog('close'); }
            }
        ]
    });
    $('#issabel-callcenter-agendar-llamada').dialog({
        autoOpen: false,
        width: 700,
        height: 350,
        modal: true,
        buttons: [
            {
                text: uidata['schedule_commit'],
                click: function() { if (do_schedule()) { $(this).dialog('close'); }}
            },
            {
                text: uidata['schedule_dismiss'],
                click: function() { $(this).dialog('close'); }
            }
        ]
    });
    $('#issabel-callcenter-disposition').dialog({
        autoOpen: false,
        width: 520,
        modal: true,
        closeOnEscape: false,
        dialogClass: 'cc-disposition-required',
        beforeClose: function() {
            return dispositionAllowClose;
        },
        open: function() {
            dispositionAllowClose = false;
            dispositionSaving = false;
            var $wrapper = $(this).parent('.ui-dialog');
            $wrapper.find('.ui-dialog-titlebar-close').hide();
            set_disposition_save_busy(false);
        },
        close: function() {
            dispositionDialogOpen = false;
            dispositionAllowClose = false;
            dispositionSaving = false;
            $('#disposition_code, #disposition_note').prop('disabled', false);
            normalizar_overlays_jquery_ui();
        },
        buttons: [
            {
                text: uidata['disposition_commit'],
                click: function() { do_save_disposition(); }
            }
        ]
    });
    $('#issabel-callcenter-disposition form').on('submit', function(e) {
        e.preventDefault();
        do_save_disposition();
    });

    load_disposition_catalog();
    normalizar_overlays_jquery_ui();
    externalurl_title = uidata['external_url_tab'];
    if (uidata.contact_search) {
        contactSearchI18n = uidata.contact_search;
    }
    setup_contact_search();
}

// Redireccionar la página entera en caso de que la sesión se haya perdido
function verificar_error_session(respuesta)
{
	if (respuesta['statusResponse'] == 'ERROR_SESSION') {
		if (respuesta['error'] != null && respuesta['error'] != '')
			alert(respuesta['error']);
		window.open('index.php', '_self');
	}
}

// El siguiente código se ejecutará cuando se presione el botón de login del agente
function do_login()
{
	$.post('index.php?menu=' + module_name + '&rawmode=yes', {
        menu:		module_name,
        rawmode:	'yes',
        action:		'doLogin',
        agent:		$('#input_agent_user').val(),
        ext:		$('#input_extension').val(),
        ext_callback: 	$('#input_extension_callback').val(),
        pass_callback: 	$('#input_password_callback').val(),
        callback:	$('#input_callback').is(':checked')
	},
	function(respuesta) {
		verificar_error_session(respuesta);
        if (respuesta['status']) {
            // Se inicia la espera del login del agente
            login_estado_espera(respuesta['message']);
            setTimeout('do_checklogin()', 1);
        } else {
            // Ha ocurrido un error
            login_estado_error(respuesta['message']);
        }
	}, 'json')
	.fail(function() {
		login_estado_error('Falha ao conectar ao servidor para login do agente!');
	});
}

// El siguiente código se ejecuta al presionar el botón de colgado
function normalizar_overlays_jquery_ui()
{
	var openDialogs = $('.ui-dialog:visible');
	var overlays = $('.ui-widget-overlay');
	if (openDialogs.length === 0) {
		overlays.remove();
		return;
	}
	while (overlays.length > openDialogs.length) {
		overlays.first().remove();
		overlays = $('.ui-widget-overlay');
	}
}

function load_disposition_catalog()
{
	$.get('index.php?menu=' + module_name + '&rawmode=yes', {
		action: 'getdispositions'
	}, function(resp) {
		verificar_error_session(resp);
		if (resp && resp.status === 'ok' && resp.dispositions) {
			dispositionCatalog = resp.dispositions;
			populate_disposition_select();
			if (dispositionDialogOpen) {
				$('#issabel-callcenter-disposition-error').hide();
				$('#issabel-callcenter-disposition').dialog('open');
				ensure_disposition_dialog();
			}
			return;
		}
		if (dispositionDialogOpen) {
			$('#issabel-callcenter-disposition-error-text').text(
				(resp && resp.message) ? resp.message : 'Não foi possível carregar as classificações.'
			);
			$('#issabel-callcenter-disposition-error').show();
			$('#issabel-callcenter-disposition').dialog('open');
		}
	}, 'json').fail(function() {
		if (dispositionDialogOpen) {
			$('#issabel-callcenter-disposition-error-text').text('Não foi possível carregar as classificações.');
			$('#issabel-callcenter-disposition-error').show();
			$('#issabel-callcenter-disposition').dialog('open');
		}
	});
}

function get_disposition_by_code(code)
{
	for (var i = 0; i < dispositionCatalog.length; i++) {
		if (dispositionCatalog[i].code === code) {
			return dispositionCatalog[i];
		}
	}
	return null;
}

function update_disposition_note_requirement()
{
	var code = $('#disposition_code').val();
	var disp = get_disposition_by_code(code);
	var requiresNote = disp && parseInt(disp.requires_note, 10) === 1;
	var $label = $('label[for="disposition_note"]');
	var $note = $('#disposition_note');

	$label.find('.disposition-note-required').remove();
	if (requiresNote) {
		$label.append(' <span class="disposition-note-required" style="color:#c00;">*</span>');
		$note.attr('placeholder', 'Informe quando retornar ou detalhes do agendamento.');
	} else {
		$note.removeAttr('placeholder');
	}
}

function populate_disposition_select()
{
	var $sel = $('#disposition_code');
	$sel.empty();
	$sel.append($('<option>').val('').text('—'));
	for (var i = 0; i < dispositionCatalog.length; i++) {
		var d = dispositionCatalog[i];
		if (d.code === 'AMD_MACHINE') {
			continue;
		}
		$sel.append($('<option>').val(d.code).text(d.label_pt));
	}
	$sel.off('change.dispositionNote').on('change.dispositionNote', update_disposition_note_requirement);
	update_disposition_note_requirement();
}

function is_disposition_dialog_visible()
{
	return $('#issabel-callcenter-disposition').parent('.ui-dialog').is(':visible');
}

function set_disposition_save_busy(busy)
{
	dispositionSaving = busy;
	var $btn = $('#issabel-callcenter-disposition').parent('.ui-dialog')
		.find('.ui-dialog-buttonpane .ui-button').first();
	if (!$btn.length) {
		return;
	}
	if (busy) {
		if (!$btn.data('cc-original-text')) {
			$btn.data('cc-original-text', $btn.button('option', 'label') || $btn.text());
		}
		$btn.button('disable');
		$btn.button('option', 'label', 'Salvando...');
	} else {
		var original = $btn.data('cc-original-text') || uidata['disposition_commit'];
		$btn.button('option', 'label', original);
		$btn.button('enable');
	}
	$('#disposition_code, #disposition_note').prop('disabled', busy);
}

function cancel_disposition_ensure_timer()
{
	if (dispositionEnsureTimer != null) {
		clearTimeout(dispositionEnsureTimer);
		dispositionEnsureTimer = null;
	}
}

function get_disposition_call_key(callinfo)
{
	if (!callinfo) {
		return '';
	}
	var callid = parseInt(callinfo.callid, 10) || 0;
	if (callid > 0) {
		return 'id:' + callid;
	}
	var seq = parseInt(callinfo.call_seq, 10) || 0;
	if (seq > 0) {
		return 'seq:' + seq;
	}
	var linkstart = normalizar_linkstart(callinfo.linkstart);
	if (linkstart !== '') {
		return 'ls:' + linkstart;
	}
	return '';
}

function registrar_snapshot_chamada_saida(callinfo)
{
	if (!callinfo || callinfo.calltype !== 'outgoing') {
		return;
	}
	var info = extrair_info_chamada_evento(callinfo);
	if (!info.callid && !info.call_seq) {
		return;
	}
	if (dispositionSaving) {
		return;
	}
	if (endedOutgoingCall || dispositionDialogOpen) {
		var pendingKey = endedOutgoingCall ? endedOutgoingCall.disposition_key : '';
		var newKey = get_disposition_call_key(info);
		if (pendingKey !== '' && newKey !== '' && pendingKey === newKey) {
			return;
		}
	}
	activeOutgoingCallSnapshot = info;
}

function limpar_snapshot_chamada_saida(callinfo)
{
	if (!activeOutgoingCallSnapshot) {
		return;
	}
	var keyAtual = get_disposition_call_key(callinfo || activeOutgoingCallSnapshot);
	var keySnapshot = get_disposition_call_key(activeOutgoingCallSnapshot);
	if (keyAtual !== '' && keyAtual === keySnapshot) {
		activeOutgoingCallSnapshot = null;
	}
}

function resolver_info_chamada_para_disposicao(callinfo)
{
	var info = extrair_info_chamada_evento(callinfo);
	if (info.calltype === 'outgoing' && info.callid) {
		return info;
	}
	if (activeOutgoingCallSnapshot && activeOutgoingCallSnapshot.calltype === 'outgoing'
		&& activeOutgoingCallSnapshot.callid) {
		return activeOutgoingCallSnapshot;
	}
	if (estadoCliente.calltype === 'outgoing' && estadoCliente.callid) {
		return extrair_info_chamada_evento(estadoCliente);
	}
	return null;
}

function processar_encerramento_chamada_saida(callinfo)
{
	var info = resolver_info_chamada_para_disposicao(callinfo);
	if (!info) {
		return;
	}
	solicitar_disposicao_chamada_saida(info);
}

function ensure_disposition_dialog(retryCount)
{
	retryCount = retryCount || 0;
	if (!endedOutgoingCall || dispositionSaving) {
		cancel_disposition_ensure_timer();
		return;
	}
	if (is_disposition_dialog_visible()) {
		cancel_disposition_ensure_timer();
		return;
	}
	if (retryCount > 12) {
		cancel_disposition_ensure_timer();
		return;
	}
	if (!dispositionCatalog.length) {
		cancel_disposition_ensure_timer();
		dispositionEnsureTimer = setTimeout(function() {
			dispositionEnsureTimer = null;
			ensure_disposition_dialog(retryCount + 1);
		}, 400);
		return;
	}
	open_disposition_dialog();
	if (!is_disposition_dialog_visible()) {
		cancel_disposition_ensure_timer();
		dispositionEnsureTimer = setTimeout(function() {
			dispositionEnsureTimer = null;
			ensure_disposition_dialog(retryCount + 1);
		}, 400);
	} else {
		cancel_disposition_ensure_timer();
	}
}

function close_disposition_dialog()
{
	cancel_disposition_ensure_timer();
	dispositionAllowClose = true;
	dispositionDialogOpen = false;
	dispositionSaving = false;
	endedOutgoingCall = null;
	$('#issabel-callcenter-disposition').dialog('close');
	set_disposition_save_busy(false);
	normalizar_overlays_jquery_ui();
}

function dismiss_disposition_for_new_call()
{
	// Não fechar classificação pendente — o agente deve salvar antes.
	if (dispositionDialogOpen || endedOutgoingCall || dispositionSaving) {
		return;
	}
}

function extrair_info_chamada_evento(item)
{
	if (!item) {
		return {
			calltype: null,
			campaign_id: null,
			callid: null,
			callnumber: null,
			linkstart: null,
			remote_channel: null,
			uniqueid: null,
			call_seq: null
		};
	}
	return {
		calltype: item.calltype || null,
		campaign_id: item.campaign_id != null ? item.campaign_id : null,
		callid: item.callid != null ? item.callid : null,
		callnumber: item.callnumber || item.txt_contacto_telefono || null,
		linkstart: item.linkstart || null,
		remote_channel: item.remote_channel || null,
		uniqueid: item.uniqueid || null,
		call_seq: item.call_seq != null ? item.call_seq : null
	};
}

function solicitar_disposicao_chamada_saida(callinfo)
{
	var info = resolver_info_chamada_para_disposicao(callinfo);
	if (!info || info.calltype !== 'outgoing' || !info.callid) {
		return;
	}
	if (dispositionSaving) {
		return;
	}
	var dispositionKey = get_disposition_call_key(info);
	if (!dispositionKey || dispositionedCallIds[dispositionKey]) {
		return;
	}
	endedOutgoingCall = {
		callid: parseInt(info.callid, 10),
		calltype: 'outgoing',
		campaign_id: info.campaign_id,
		disposition_key: dispositionKey
	};
	if (dispositionDialogOpen && is_disposition_dialog_visible()) {
		return;
	}
	dispositionDialogOpen = false;
	open_disposition_dialog();
	ensure_disposition_dialog();
}

function preparar_disposicao_ao_desligar()
{
	processar_encerramento_chamada_saida(estadoCliente);
}

function open_disposition_dialog()
{
	if (!endedOutgoingCall || dispositionSaving) {
		return;
	}
	if (dispositionDialogOpen && !is_disposition_dialog_visible()) {
		dispositionDialogOpen = false;
	}
	if (dispositionDialogOpen) {
		return;
	}
	close_contact_lookup_modal();
	dispositionDialogOpen = true;
	$('#disposition_note').val('');
	$('#issabel-callcenter-disposition-error').hide();
	if (!dispositionCatalog.length) {
		load_disposition_catalog();
		return;
	}
	populate_disposition_select();
	$('#issabel-callcenter-disposition').dialog('open');
	ensure_disposition_dialog();
}

function do_save_disposition()
{
	if (!endedOutgoingCall || dispositionSaving) {
		return;
	}
	var code = $('#disposition_code').val();
	var note = $.trim($('#disposition_note').val());
	var disp = get_disposition_by_code(code);
	if (!code) {
		$('#issabel-callcenter-disposition-error-text').text('Selecione uma classificação.');
		$('#issabel-callcenter-disposition-error').show();
		return;
	}
	if (disp && parseInt(disp.requires_note, 10) === 1 && note === '') {
		$('#issabel-callcenter-disposition-error-text').text('Observação obrigatória para esta classificação.');
		$('#issabel-callcenter-disposition-error').show();
		$('#disposition_note').focus();
		return;
	}

	var payload = {
		menu: module_name,
		rawmode: 'yes',
		action: 'savedisposition',
		callid: endedOutgoingCall.callid,
		calltype: endedOutgoingCall.calltype,
		disposition_code: code,
		disposition_note: note
	};

	$('#issabel-callcenter-disposition-error').hide();
	set_disposition_save_busy(true);

	$.post('index.php?menu=' + module_name + '&rawmode=yes', payload, function(resp) {
		verificar_error_session(resp);
		if (resp.action === 'error') {
			set_disposition_save_busy(false);
			$('#issabel-callcenter-disposition-error-text').text(resp.message);
			$('#issabel-callcenter-disposition-error').show();
			return;
		}
		var savedCallId = endedOutgoingCall ? parseInt(endedOutgoingCall.callid, 10) : 0;
		var savedDispositionKey = endedOutgoingCall ? endedOutgoingCall.disposition_key : '';
		close_disposition_dialog();
		if (savedDispositionKey) {
			dispositionedCallIds[savedDispositionKey] = true;
		} else if (savedCallId) {
			dispositionedCallIds['id:' + savedCallId] = true;
		}
		limpar_snapshot_chamada_saida({ callid: savedCallId, call_seq: null, linkstart: null });
		mostrar_mensaje_info(resp.message);
		syncPendingCall = true;
		do_refresh_call_panel();
	}, 'json').fail(function() {
		set_disposition_save_busy(false);
		$('#issabel-callcenter-disposition-error-text').text('Falha ao salvar classificação.');
		$('#issabel-callcenter-disposition-error').show();
	});
}

function do_hangup()
{
	preparar_disposicao_ao_desligar();
	$('#btn_hangup').button('disable');
	$.post('index.php?menu=' + module_name + '&rawmode=yes', {
		menu:		module_name,
		rawmode:	'yes',
		action:		'hangup'
	},
	function (respuesta) {
		verificar_error_session(respuesta);
        if (respuesta['action'] == 'error') {
        	mostrar_mensaje_error(respuesta['message']);
            $('#btn_hangup').button('enable');
        }

        // El cambio de estado de la interfaz se delega a la revisión
        // periódica del estado del agente.
	}, 'json')
	.fail(function() {
		mostrar_mensaje_error('Falha ao conectar ao servidor para executar a requisição!');
	});
}

// Función que verifica si se ha completado el proceso de login
function do_checklogin()
{
	$.post('index.php?menu=' + module_name + '&rawmode=yes', {
			menu:		module_name,
			rawmode:	'yes',
			action:		'checkLogin'
		},
		function (respuesta) {
			verificar_error_session(respuesta);
	        if (respuesta['action'] == 'error') {
	            // El login ha concluido con un error
	            login_estado_error(respuesta['message']);
	        }
	        if (respuesta['action'] == 'wait') {
	            // Todavía no se termina proceso login, se espera
	            setTimeout('do_checklogin()', 1);
	        }
	        if (respuesta['action'] == 'login') {
	            // Login de agente ha tenido éxito, se refresca para mostrar formulario
	            window.open('index.php?menu=' + module_name, "_self");
	        }
    	}, 'json')
    	.fail(function() {
    		login_estado_error('Falha ao conectar ao servidor para verificar login do agente!');
    	});
}

function stop_agent_console_polling()
{
	agentConsolePolling = false;
	if (checkStatusTimer != null) {
		clearTimeout(checkStatusTimer);
		checkStatusTimer = null;
	}
	if (checkStatusXhr != null) {
		try { checkStatusXhr.abort(); } catch (e) {}
		checkStatusXhr = null;
	}
	if (evtSource != null) {
		try { evtSource.close(); } catch (e) {}
		evtSource = null;
	}
}

// El siguiente código se ejecuta al presionar el botón de fin de sesión
function do_logout()
{
    stop_agent_console_polling();

    if (isVivoViabilidadeAtiva()) {
        VivoVendas.onAgentLogout();
    }

    $.post('index.php?menu=' + module_name + '&rawmode=yes', {
		menu:		module_name,
		rawmode:	'yes',
		action:		'agentLogout'
	},
	function (respuesta) {
		verificar_error_session(respuesta);
        if (respuesta['action'] == 'error') {
        	mostrar_mensaje_error(respuesta['message']);
        }

        // Se asume que a pesar del error, el agente está deslogoneado
        window.open('index.php?menu=' + module_name, "_self");
	}, 'json')
	.fail(function() {
		// Mesmo com falha de rede, tenta voltar à tela de login
		window.open('index.php?menu=' + module_name, "_self");
	});
}

// Cambiar el mensaje de login al estado de espera
function login_estado_espera(msg)
{
    $('#login_icono_espera').attr("style", "visibility: visible; position: none;");
    $('#login_fila_estado').attr("style", "visibility: visible; position: none;");
    $('#login_msg_espera').text(msg);
    $('#login_msg_error').text("");
}

// Cambiar el mensaje de login al estado de error
function login_estado_error(msg)
{
    $('#login_icono_espera').attr("style", "visibility: hidden; position: absolute;");
    $('#login_fila_estado').attr("style", "visibility: visible; position: none;");
    $('#login_msg_espera').text("");
    $('#login_msg_error').text(msg);
}

// Cambiar el mensaje de login al estado ocioso
function login_estado_ocioso()
{
    $('#login_icono_espera').attr("style", "visibility: hidden; position: absolute;");
    $('#login_fila_estado').attr("style", "visibility: hidden; position: absolute;");
    $('#login_msg_espera').text("");
    $('#login_msg_error').text("");
}

function do_break()
{
	$.post('index.php?menu=' + module_name + '&rawmode=yes', {
		menu:		module_name,
		rawmode:	'yes',
		action:		'break',
		breakid:	$('#break_select').val()
	},
	function (respuesta) {
		verificar_error_session(respuesta);
        if (respuesta['action'] == 'error') {
        	mostrar_mensaje_error(respuesta['message']);
        }

        // El cambio de estado de la interfaz se delega a la revisión
        // periódica del estado del agente.
        // TODO: definir evento agentbreakenter y agentbreakexit
	}, 'json')
	.fail(function() {
		mostrar_mensaje_error('Falha ao conectar ao servidor para executar a requisição!');
	});
}

function do_unbreak()
{
	// Botón está en estado de quitar break
    $.post('index.php?menu=' + module_name + '&rawmode=yes', {
		menu:		module_name,
		rawmode:	'yes',
		action:		'unbreak'
	},
	function (respuesta) {
		verificar_error_session(respuesta);
        if (respuesta['action'] == 'error') {
        	mostrar_mensaje_error(respuesta['message']);
        }

        // El cambio de estado de la interfaz se delega a la revisión
        // periódica del estado del agente.
        // TODO: definir evento agentbreakenter y agentbreakexit
	}, 'json')
	.fail(function() {
		mostrar_mensaje_error('Falha ao conectar ao servidor para executar a requisição!');
	});
}

function do_transfer()
{
	$.post('index.php?menu=' + module_name + '&rawmode=yes', {
		menu:		module_name,
		rawmode:	'yes',
		action:		'transfer',
		extension:	$('#transfer_extension').val(),
		atxfer: 	$('#transfer_type_attended').is(':checked')
	},
	function (respuesta) {
		verificar_error_session(respuesta);
        if (respuesta['action'] == 'error') {
        	mostrar_mensaje_error(respuesta['message']);
        }

        // El cambio de estado de la interfaz se delega a la revisión
        // periódica del estado del agente.
	}, 'json')
	.fail(function() {
		mostrar_mensaje_error('Falha ao conectar ao servidor para executar a requisição!');
	});
}

function do_confirm_contact()
{
	$.post('index.php?menu=' + module_name + '&rawmode=yes', {
		menu:		module_name,
		rawmode:	'yes',
		action:		'confirm_contact',
		id_contact:	$('#llamada_entrante_contacto_id').val()
	},
	function (respuesta) {
		verificar_error_session(respuesta);
        if (respuesta['action'] == 'error') {
        	mostrar_mensaje_error(respuesta['message']);
        } else {
        	mostrar_mensaje_info(respuesta['message']);
        }

	}, 'json')
	.fail(function() {
		mostrar_mensaje_error('Falha ao conectar ao servidor para executar a requisição!');
	});
}

function do_schedule()
{
	// Verificar que se ha elegido realmente una fecha
	if ($('#schedule_type_bydate').is(':checked') &&
		($('#schedule_date_start').datepicker('getDate') == null || $('#schedule_date_end').datepicker('getDate') == null )) {

		$('#issabel-callcenter-agendar-llamada-error-message-text').text(schedule_call_error_msg_missing_date);
		$('#issabel-callcenter-agendar-llamada-error-message').show('slow', 'linear', function() {
			setTimeout(function() {
				$('#issabel-callcenter-agendar-llamada-error-message').fadeOut();
			}, 5000);
		});
		return false;
	}
	$.post('index.php?menu=' + module_name + '&rawmode=yes', {
		menu:		module_name,
		rawmode:	'yes',
		action:		'schedule',
		data:		{
			schedule_new_phone:		$('#schedule_new_phone').val(),
			schedule_new_name:		$('#schedule_new_name').val(),
			schedule_use_daterange:	$('#schedule_type_bydate').is(':checked'),
			schedule_use_sameagent:	$('#schedule_same_agent').is(':checked'),
			schedule_date_start:	$('#schedule_date_start').val(),	// Asume yyyy-mm-dd
			schedule_date_end:		$('#schedule_date_end').val(),		// Asume yyyy-mm-dd
			schedule_time_start:	$('#schedule_time_start_hh').val() + ':' + $('#schedule_time_start_mm').val() + ':00',
			schedule_time_end:		$('#schedule_time_end_hh').val() + ':' + $('#schedule_time_end_mm').val() + ':59'
		}
	},
	function (respuesta) {
		verificar_error_session(respuesta);
        if (respuesta['action'] == 'error') {
        	mostrar_mensaje_error(respuesta['message']);
        } else {
        	mostrar_mensaje_info(respuesta['message']);
        }

	}, 'json')
	.fail(function() {
		mostrar_mensaje_error('Falha ao conectar ao servidor para executar a requisição!');
	});
	return true;
}

function do_save_forms()
{
	$.post('index.php?menu=' + module_name + '&rawmode=yes', {
		menu:		module_name,
		rawmode:	'yes',
		action:		'saveforms',
		data:		$('.issabel-callcenter-field').map(function() {
						return [[this.id, $(this).val()]];
					}).get()
	},
	function (respuesta) {
		verificar_error_session(respuesta);
        if (respuesta['action'] == 'error') {
        	mostrar_mensaje_error(respuesta['message']);
        } else {
        	mostrar_mensaje_info(respuesta['message']);
        }

	}, 'json')
	.fail(function() {
		mostrar_mensaje_error('Falha ao conectar ao servidor para executar a requisição!');
	});
}

function do_ping()
{
	$.get('index.php', {menu: module_name, action: 'ping', rawmode: 'yes'}, function (respuesta) {
		verificar_error_session(respuesta);
		setTimeout(do_ping, (respuesta['gc_maxlifetime'] / 2) * 1000);
	});
}

function do_checkstatus()
{
    if (!agentConsolePolling) {
        return;
    }
    params = {
        menu:       module_name,
        rawmode:    'yes',
        action:     'checkStatus',
        clientstate: estadoCliente
    };
    /*if (window.EventSource) {
       params['serverevents'] = true;
        evtSource = new EventSource('index.php?' + $.param(params));
        evtSource.onmessage = function(event) {
            manejarRespuestaStatus($.parseJSON(event.data));
        }
        evtSource.onerror = function(event) {
            mostrar_mensaje_error('Conexão perdida com o servidor (SSE), tentando novamente...');
        }

        // Iniciar el ping de inmediato
        setTimeout(do_ping, 1);
    } else {*/
        checkStatusXhr = $.post('index.php?menu=' + module_name + '&rawmode=yes', params,
        function (respuesta) {
            checkStatusXhr = null;
            if (!agentConsolePolling) {
                return;
            }
            verificar_error_session(respuesta);
            manejarRespuestaStatus(respuesta);
            $('#issabel-callcenter-error-message').hide();

            // Lanzar el método de inmediato
            checkStatusTimer = setTimeout(do_checkstatus, 1);
        }, 'json').fail(function(jqXHR, textStatus) {
            checkStatusXhr = null;
            if (!agentConsolePolling || textStatus === 'abort') {
                return;
            }
            mostrar_mensaje_error('Conexão perdida com o servidor, tentando novamente...');
            checkStatusTimer = setTimeout(do_checkstatus, 5000);
        });
    //}
}


function normalizar_linkstart(linkstart)
{
	if (!linkstart) return '';
	var parsed = Date.parse(String(linkstart).replace(' ', 'T'));
	if (!isNaN(parsed)) {
		var d = new Date(parsed);
		return d.getFullYear() + '-' +
			('0' + (d.getMonth() + 1)).slice(-2) + '-' +
			('0' + d.getDate()).slice(-2) + ' ' +
			('0' + d.getHours()).slice(-2) + ':' +
			('0' + d.getMinutes()).slice(-2) + ':' +
			('0' + d.getSeconds()).slice(-2);
	}
	return String(linkstart);
}

function es_misma_llamada_activa(datos)
{
	if (estadoCliente.calltype == null || datos.calltype == null) {
		return false;
	}
	var seqCliente = parseInt(estadoCliente.call_seq, 10) || 0;
	var seqServidor = parseInt(datos.call_seq, 10) || 0;
	if (seqServidor > 0 && seqCliente > 0) {
		return seqCliente === seqServidor;
	}
	if (estadoCliente.calltype !== datos.calltype) {
		return false;
	}
	if ((estadoCliente.campaign_id || null) !== (datos.campaign_id || null)) {
		return false;
	}
	var callidServidor = parseInt(datos.callid, 10) || 0;
	if (callidServidor > 0) {
		return (parseInt(estadoCliente.callid, 10) || 0) === callidServidor;
	}
	var telefoneCliente = estadoCliente.callnumber || '';
	var telefoneServidor = datos.callnumber || datos.txt_contacto_telefono || '';
	if (telefoneCliente !== telefoneServidor) {
		return false;
	}
	var linkCliente = normalizar_linkstart(estadoCliente.linkstart);
	var linkServidor = normalizar_linkstart(datos.linkstart);
	if (linkCliente !== '' && linkServidor !== '') {
		return linkCliente === linkServidor;
	}
	var chanCliente = estadoCliente.remote_channel || '';
	var chanServidor = datos.remote_channel || '';
	if (chanCliente !== '' && chanServidor !== '') {
		return chanCliente === chanServidor;
	}
	var uidCliente = estadoCliente.uniqueid || '';
	var uidServidor = datos.uniqueid || '';
	if (uidCliente !== '' && uidServidor !== '') {
		return uidCliente === uidServidor;
	}
	if (linkCliente !== '' && linkServidor === '') {
		return true;
	}
	return false;
}

function es_evento_mesma_llamada_activa(datos)
{
	if (estadoCliente.calltype == null) {
		return true;
	}
	if (datos == null || datos.calltype == null) {
		return true;
	}
	return es_misma_llamada_activa(datos);
}

function limpiar_panel_llamada()
{
	$('#issabel-callcenter-llamada-info')
		.css('color', '#778899')
		.empty();
	$('#issabel-callcenter-llamada-script').empty();
	$('#issabel-callcenter-llamada-form').empty();
	$('#llamada_entrante_contacto_telefono, #llamada_saliente_contacto_telefono').text('');
	$('#llamada_saliente_nombres').text('');
}

function painel_tem_conteudo(datos)
{
	if (!datos) return false;
	var info = datos.llamada_informacion;
	if (info != null) {
		if (typeof info === 'string') {
			if ($.trim(info.replace(/<[^>]*>/g, '')) !== '') {
				return true;
			}
		} else {
			return true;
		}
	}
	var telefone = datos.txt_contacto_telefono || datos.callnumber || '';
	return $.trim(telefone) !== '';
}

function painel_dom_tem_conteudo()
{
	var $info = $('#issabel-callcenter-llamada-info');
	if (!$info.length) return false;
	return $.trim($info.text()) !== '';
}

function cancel_refresh_call_panel()
{
	if (refreshCallPanelTimer != null) {
		clearTimeout(refreshCallPanelTimer);
		refreshCallPanelTimer = null;
	}
	refreshCallPanelAttempts = 0;
}

function schedule_refresh_call_panel(delayMs)
{
	if (refreshCallPanelTimer != null) {
		clearTimeout(refreshCallPanelTimer);
	}
	refreshCallPanelTimer = setTimeout(function() {
		refreshCallPanelTimer = null;
		do_refresh_call_panel();
	}, delayMs);
}

function do_refresh_call_panel()
{
	if (!syncPendingCall && estadoCliente.calltype == null) {
		cancel_refresh_call_panel();
		return;
	}
	if (refreshCallPanelAttempts >= REFRESH_CALL_PANEL_MAX_ATTEMPTS) {
		syncPendingCall = false;
		cancel_refresh_call_panel();
		return;
	}
	refreshCallPanelAttempts++;

	$.post('index.php?menu=' + module_name + '&rawmode=yes', {
		menu: module_name,
		rawmode: 'yes',
		action: 'refreshCallPanel'
	}, function(respuesta) {
		verificar_error_session(respuesta);
		if (!respuesta || !respuesta.length) {
			schedule_refresh_call_panel(600);
			return;
		}
		for (var j = 0; j < respuesta.length; j++) {
			var item = respuesta[j];
			if (item.event === 'logged-out') {
				window.open('index.php?menu=' + module_name, '_self');
				return;
			}
			if (item.event === 'agentlinked' || item.event === 'callprefetch') {
				manejarRespuestaStatus([item]);
				if (painel_tem_conteudo(item) || painel_dom_tem_conteudo()) {
					syncPendingCall = false;
					cancel_refresh_call_panel();
				} else {
					schedule_refresh_call_panel(600);
				}
				return;
			}
		}
		schedule_refresh_call_panel(800);
	}, 'json').fail(function() {
		schedule_refresh_call_panel(1200);
	});
}

function verificar_sincronizacao_painel()
{
	if (estadoCliente.calltype != null && !painel_dom_tem_conteudo()) {
		syncPendingCall = true;
		estadoCliente.panel_loaded = false;
		schedule_refresh_call_panel(250);
	}
}

function aplicar_panel_llamada(datos)
{
	$('#issabel-callcenter-llamada-info')
		.css('color', '')
		.empty()
		.append(datos.llamada_informacion || '');
	$('#issabel-callcenter-llamada-script')
		.empty()
		.append(datos.llamada_script || '');
	// Área Formulários reservada para viabilidade Vivo (dados vêm de Informações).
	if (isVivoViabilidadeAtiva() && VivoVendas.prepareFormArea) {
		VivoVendas.prepareFormArea();
	} else {
		$('#issabel-callcenter-llamada-form')
			.empty()
			.append(datos.llamada_formulario || '');
		apply_form_styles();
	}
	$('#llamada_entrante_contacto_telefono, #llamada_saliente_contacto_telefono')
		.text(datos.txt_contacto_telefono || '');

	if ($('#llamada_entrante_contacto_id').length) {
		$('#llamada_entrante_contacto_id').button();
	}
	if ($('#btn_confirmar_contacto').length) {
		$('#btn_confirmar_contacto').button();
		if (datos.puede_confirmar_contacto) {
			$('#btn_confirmar_contacto').button('enable');
		} else {
			$('#btn_confirmar_contacto').button('disable');
		}
		$('#btn_confirmar_contacto').off('click').on('click', do_confirm_contact);
	}

	if ($('#issabel-callcenter-llamada-paneles').length > 0) {
		try {
			$('#issabel-callcenter-llamada-paneles').layout('resizeAll');
			$('#issabel-callcenter-llamada-paneles-izq').layout('resizeAll');
		} catch (e) { /* layout pode não estar inicializado */ }
	}

	if (isVivoViabilidadeAtiva()) {
		setTimeout(function() { VivoVendas.onCallPanelUpdated(datos); }, 150);
	}

	return painel_tem_conteudo(datos);
}

function manejarRespuestaStatus(respuesta)
{
    // Garantir que encerramentos sejam processados antes de novos atendimentos.
    if (respuesta && respuesta.length > 1) {
        respuesta.sort(function(a, b) {
            var prio = function(ev) {
                if (ev === 'agentunlinked') return 0;
                if (ev === 'callprefetch') return 1;
                if (ev === 'agentlinked') return 2;
                return 3;
            };
            return prio(a.event) - prio(b.event);
        });
    }
    //console.log(respuesta);
	for (var i in respuesta) {
        var item = respuesta[i];
        var incomingSignal = (
            item.calltype === 'incoming' ||
            item.event === 'waitingenter' ||
            item.waitingcall === true
        );

        if (incomingSignal) {
            set_webphone_incoming_state(true);
            open_webphone_drawer();
        }

        var stopIncomingSignal = (
            item.event === 'waitingexit' ||
            item.event === 'agentunlinked' ||
            item.calltype === 'outgoing'
        );
        if ((stopIncomingSignal || item.callid == null) && estadoCliente.calltype !== 'incoming') {
            set_webphone_incoming_state(false);
        }

		if (item.txt_estado_agente_inicial != null)
			$('#issabel-callcenter-estado-agente-texto').text(item.txt_estado_agente_inicial);
		if (item.class_estado_agente_inicial != null)
			$('#issabel-callcenter-estado-agente')
				.removeClass('issabel-callcenter-class-estado-ocioso')
				.removeClass('issabel-callcenter-class-estado-break')
				.removeClass('issabel-callcenter-class-estado-activo')
				.removeClass('issabel-callcenter-class-estado-esperando')
				.addClass(item.class_estado_agente_inicial);

        // Não desabilitar botões críticos com base apenas em estado visual.
		if (item.timer_seconds != null) {
			if (item.timer_seconds !== '') {
				iniciar_cronometro(item.timer_seconds);
			} else {
				iniciar_cronometro(null);
			}
		}

		switch (item.event) {
		case 'logged-out':
			// El refresco debería conducir a la página de login
			stop_agent_console_polling();
			window.open('index.php?menu=' + module_name, "_self");
			return;
		case 'breakenter':
			// El agente ha entrado en break
			estadoCliente.break_id = respuesta[i].break_id;
			$('#btn_togglebreak')
				.removeClass('issabel-callcenter-boton-break')
				.addClass('issabel-callcenter-boton-unbreak')
				.children('span').text(respuesta[i].txt_btn_break);
			break;
		case 'breakexit':
			// El agente ha salido del break
			estadoCliente.break_id = null;
			$('#btn_togglebreak')
				.removeClass('issabel-callcenter-boton-unbreak')
				.addClass('issabel-callcenter-boton-break')
				.children('span').text(respuesta[i].txt_btn_break);
			break;
		case 'holdenter':
			estadoCliente.onhold = true;
			// TODO
			break;
		case 'holdexit':
			estadoCliente.onhold = false;
			// TODO
			break;
		case 'callprefetch':
			{
				var novoCallid = parseInt(respuesta[i].callid, 10) || 0;
				var callidAtual = parseInt(estadoCliente.callid, 10) || 0;
				var chamadaNova = novoCallid > 0 && novoCallid !== callidAtual;
				if (chamadaNova || !es_misma_llamada_activa(respuesta[i]) || estadoCliente.calltype == null) {
					estadoCliente.calltype = respuesta[i].calltype;
					estadoCliente.campaign_id = respuesta[i].campaign_id;
					estadoCliente.callid = respuesta[i].callid;
					estadoCliente.callnumber = respuesta[i].callnumber || respuesta[i].txt_contacto_telefono || null;
					if (respuesta[i].call_seq != null) {
						estadoCliente.call_seq = respuesta[i].call_seq;
					}
					var panelOk = aplicar_panel_llamada(respuesta[i]);
					estadoCliente.panel_loaded = panelOk;
					if (respuesta[i].calltype == 'outgoing') {
						$('#llamada_saliente_nombres').text(respuesta[i].txt_contacto_nombres);
						registrar_snapshot_chamada_saida(respuesta[i]);
					}
					if (!panelOk) {
						syncPendingCall = true;
						schedule_refresh_call_panel(300);
					}
				}
			}
			break;
		case 'agentlinked':
			// El agente ha recibido una llamada
			normalizar_overlays_jquery_ui();
			dismiss_disposition_for_new_call();
			estadoCliente.calltype = respuesta[i].calltype;
			estadoCliente.campaign_id = respuesta[i].campaign_id;
			estadoCliente.callid = respuesta[i].callid;
			estadoCliente.callnumber = respuesta[i].callnumber || respuesta[i].txt_contacto_telefono || null;
			estadoCliente.linkstart = respuesta[i].linkstart || null;
			estadoCliente.remote_channel = respuesta[i].remote_channel || null;
			estadoCliente.uniqueid = respuesta[i].uniqueid || null;
			estadoCliente.call_seq = respuesta[i].call_seq || null;
			$('#btn_hangup').button('enable');
			$('#btn_transfer').button('enable');
			$('#issabel-callcenter-cronometro').text(respuesta[i].cronometro);
			var panelCarregado = aplicar_panel_llamada(respuesta[i]);
			estadoCliente.panel_loaded = panelCarregado;
			if (!panelCarregado) {
				syncPendingCall = true;
				schedule_refresh_call_panel(300);
			} else {
				cancel_refresh_call_panel();
				refreshCallPanelAttempts = 0;
				syncPendingCall = false;
			}
			$('#schedule_new_phone').val(respuesta[i].txt_contacto_telefono);

			// Garantir que a aba "Chamada" esteja visível com os dados atualizados
			try {
				$('#issabel-callcenter-cejillas-contenido').tabs('option', 'active', 0);
			} catch (e) { /* tabs pode não estar pronto */ }

			// Preparar y mostrar la barra correspondiente
			if (respuesta[i].calltype == 'incoming') {
                set_webphone_incoming_state(true);
                open_webphone_drawer();
			} else if (respuesta[i].calltype == 'outgoing') {
				$('#llamada_saliente_nombres').text(respuesta[i].txt_contacto_nombres);
				$('#schedule_new_name').val(respuesta[i].txt_contacto_nombres);
				$('#btn_agendar_llamada').button('enable');
				registrar_snapshot_chamada_saida(respuesta[i]);
			}

		    $('#btn_guardar_formularios').button('enable');
            if (isVivoViabilidadeAtiva()) {
                $('#btn_guardar_formularios').hide();
            }
            if (!respuesta[i].urlopentype3){
                respuesta[i].urlopentype3 = "DELETE";
            }
            abrir_url_externo3(respuesta[i].urlopentype3, respuesta[i].url3, respuesta[i].urldescription3);

            if (!respuesta[i].urlopentype2){
                respuesta[i].urlopentype2 = "DELETE";
            }
            abrir_url_externo2(respuesta[i].urlopentype2, respuesta[i].url2, respuesta[i].urldescription2);

            if (!respuesta[i].urlopentype){
                respuesta[i].urlopentype = "DELETE";
            }
			abrir_url_externo(respuesta[i].urlopentype, respuesta[i].url, respuesta[i].urldescription);
			break;
		case 'agentunlinked':
			processar_encerramento_chamada_saida(respuesta[i]);

			if (!es_evento_mesma_llamada_activa(respuesta[i]) && estadoCliente.calltype != null) {
				break;
			}
	        // El agente se ha desconectado de la llamada
		    var l_calltype = estadoCliente.calltype;
		    var l_campaign_id = estadoCliente.campaign_id;
		    var l_callid = estadoCliente.callid;
			limpar_snapshot_chamada_saida(respuesta[i]);
			estadoCliente.calltype = null;
			estadoCliente.campaign_id = null;
			estadoCliente.callid = null;
			estadoCliente.callnumber = null;
			estadoCliente.linkstart = null;
			estadoCliente.remote_channel = null;
			estadoCliente.uniqueid = null;
			estadoCliente.call_seq = null;
			estadoCliente.panel_loaded = false;
			syncPendingCall = false;
			cancel_refresh_call_panel();

			$('#btn_hangup').button('enable');
	        $('#btn_transfer').button('enable');
	        if (l_calltype == 'incoming') {
	            $('#btn_agendar_llamada').button('disable');
	        }
	        $('#issabel-callcenter-cronometro').text('00:00:00');

	        // Vaciar las áreas para la llamada
			limpiar_panel_llamada();
            if (isVivoViabilidadeAtiva()) {
                VivoVendas.onCallEnded();
            }
            set_webphone_incoming_state(false);
            close_contact_lookup_modal();
			break;
		case 'waitingenter':
			estadoCliente.waitingcall = true;
            set_webphone_incoming_state(true);
            open_webphone_drawer();
			break;
		case 'waitingexit':
			estadoCliente.waitingcall = false;
            set_webphone_incoming_state(false);
			break;
		}
	}
	verificar_sincronizacao_painel();
}

function mostrar_mensaje_info(s)
{
	$('#issabel-callcenter-info-message-text').text(s);
	$('#issabel-callcenter-info-message').show('slow', 'linear', function() {
		setTimeout(function() {
			$('#issabel-callcenter-info-message').fadeOut();
		}, 5000);
	});
}

function mostrar_mensaje_error(s)
{
	$('#issabel-callcenter-error-message-text').text(s);
	$('#issabel-callcenter-error-message').show('slow', 'linear', function() {
		setTimeout(function() {
			$('#issabel-callcenter-error-message').fadeOut();
		}, 5000);
	});
}

function abrir_url_externo(urlopentype, url, title)
{
		switch (urlopentype) {
		case 'iframe':
			if (jqueryui_tabs_use_refresh) {
			    // Se quita la cejilla anterior. Se asume que se fue marcada con clase .externalurl
		    	$('#issabel-callcenter-cejillas-contenido').find('.ui-tabs-nav li.tab-externalurl').remove();
			    $('#tabs-externalurl').remove();

                if ($('#externalurl-btn').length) {
                    $('#externalurl-btn').remove();
                }

			    // Se agrega la nueva cejilla, si existe
			    if (url != null) {
			        $('#issabel-callcenter-cejillas-contenido').append(
			            '<div id="tabs-externalurl"><iframe scrolling="auto" height="450" frameborder="0" width="100%" src="' + url + '" /></div>');
			        $('<li class="tab-externalurl"><a href="#tabs-externalurl">'+title+'</a></li>')
			            .appendTo('#issabel-callcenter-cejillas-contenido > .ui-tabs-nav');
			    }

			    // Aplicar cambios
			    $('#issabel-callcenter-cejillas-contenido').tabs('refresh');
		    } else {
                externalurl = url;
                $('#issabel-callcenter-cejillas-contenido').tabs('remove', '#tabs-externalurl');
                $('#issabel-callcenter-cejillas-contenido').tabs('add', '#tabs-externalurl', title);
		    }
			break;
		case 'jsonp':
			$.ajax(url, {
				dataType: 'jsonp',
				context:	document
			});
			break;
		case 'window':
            // Se quita la cejilla anterior. Se asume que se fue marcada con la clase .tab-externalurl
            $('#issabel-callcenter-cejillas-contenido').find('.ui-tabs-nav li.tab-externalurl').remove();
            $('#tabs-externalurl').remove();

            // Eliminar cualquier botón existente antes de agregar uno nuevo
            $('#externalurl-btn').remove();

            // Se agrega la nueva cejilla, si existe
            if (url != null) {
                $('<button id="externalurl-btn" class="externalurl-btn">' + title + '</button>')
                    .appendTo('#issabel-callcenter-cejillas-contenido > .ui-tabs-nav');

                // Agregar evento de clic al botón
                $('#externalurl-btn').on('click', function () {
                    if (url) {
                        window.open(url, '_blank');
                    }
                });
            }
            break;
        default:
            break;
		}
}

function abrir_url_externo2(urlopentype, url2, title)
{
    if (urlopentype != null) {
        switch (urlopentype) {
        case 'iframe':
            if (jqueryui_tabs_use_refresh) {
                // Se quita la cejilla anterior. Se asume que se fue marcada con clase .externalurl
                $('#issabel-callcenter-cejillas-contenido').find('.ui-tabs-nav li.tab-externalurl2').remove();
                $('#tabs-externalurl2').remove();

                if ($('.externalurl2-btn').length) {
                    $('.externalurl2-btn').remove();
                }

                // Se agrega la nueva cejilla, si existe
                if (url2 != null) {
                    $('#issabel-callcenter-cejillas-contenido').append(
                        '<div id="tabs-externalurl2"><iframe scrolling="auto" height="450" frameborder="0" width="100%" src="' + url2 + '" /></div>');
                    $('<li class="tab-externalurl2"><a href="#tabs-externalurl2">'+title+'</a></li>')
                        .appendTo('#issabel-callcenter-cejillas-contenido > .ui-tabs-nav');
                }

                // Aplicar cambios
                $('#issabel-callcenter-cejillas-contenido').tabs('refresh');
            } else {
                externalurl2 = url2;
                $('#issabel-callcenter-cejillas-contenido').tabs('remove', '#tabs-externalurl2');
                $('#issabel-callcenter-cejillas-contenido').tabs('add', '#tabs-externalurl2', title);
            }
            break;
        case 'jsonp':
            $.ajax(url2, {
                dataType: 'jsonp',
                context:    document
            });
            break;
        case 'window':
        default:
            // Se quita la cejilla anterior. Se asume que se fue marcada con la clase .tab-externalurl
            $('#issabel-callcenter-cejillas-contenido').find('.ui-tabs-nav li.tab-externalurl2').remove();
            $('#tabs-externalurl2').remove();

            // Eliminar cualquier botón existente antes de agregar uno nuevo
            $('#externalurl2-btn').remove();

            // Se agrega la nueva cejilla, si existe
            if (url2 != null) {
                // Agregar el botón con un ID
                $('<button id="externalurl2-btn" class="externalurl-btn">' + title + '</button>')
                    .appendTo('#issabel-callcenter-cejillas-contenido > .ui-tabs-nav');

                // Agregar evento de clic al botón
                $('#externalurl2-btn').on('click', function () {
                    if (url2) {
                        window.open(url2, '_blank');
                    }
                });
            }
            break;
        }
    }
}

function abrir_url_externo3(urlopentype, url3, title)
{
    if (urlopentype != null) {
        switch (urlopentype) {
        case 'iframe':
            if (jqueryui_tabs_use_refresh) {
                // Se quita la cejilla anterior. Se asume que se fue marcada con clase .externalurl
                $('#issabel-callcenter-cejillas-contenido').find('.ui-tabs-nav li.tab-externalurl3').remove();
                $('#tabs-externalurl3').remove();

                if ($('.externalurl3-btn').length) {
                    $('.externalurl3-btn').remove();
                }

                // Se agrega la nueva cejilla, si existe
                if (url3 != null) {
                    $('#issabel-callcenter-cejillas-contenido').append(
                        '<div id="tabs-externalurl3"><iframe scrolling="auto" height="450" frameborder="0" width="100%" src="' + url3 + '" /></div>');
                    $('<li class="tab-externalurl3"><a href="#tabs-externalurl3">'+title+'</a></li>')
                        .appendTo('#issabel-callcenter-cejillas-contenido > .ui-tabs-nav');
                }

                // Aplicar cambios
                $('#issabel-callcenter-cejillas-contenido').tabs('refresh');
            } else {
                externalurl3 = url3;
                $('#issabel-callcenter-cejillas-contenido').tabs('remove', '#tabs-externalurl3');
                $('#issabel-callcenter-cejillas-contenido').tabs('add', '#tabs-externalurl3', title);
            }
            break;
        case 'jsonp':
            $.ajax(url3, {
                dataType: 'jsonp',
                context:    document
            });
            break;
        case 'window':
        default:
            // Se quita la cejilla anterior. Se asume que se fue marcada con la clase .tab-externalurl
            $('#issabel-callcenter-cejillas-contenido').find('.ui-tabs-nav li.tab-externalurl3').remove();
            $('#tabs-externalurl3').remove();

            // Eliminar cualquier botón existente antes de agregar uno nuevo
            $('#externalurl3-btn').remove();

            // Se agrega la nueva cejilla, si existe
            if (url3 != null) {
                $('<button id="externalurl3-btn" class="externalurl-btn">' + title + '</button>')
                    .appendTo('#issabel-callcenter-cejillas-contenido > .ui-tabs-nav');

                // Agregar evento de clic al botón
                $('#externalurl3-btn').on('click', function () {
                    if (url3) {
                        window.open(url3, '_blank');
                    }
                });
            }
            break;
        }
    }
}

function setup_contact_search()
{
    if (!$('#cc_contact_search_phone').length) return;

    $('#btn_search_contact').off('click.ccsearch').on('click.ccsearch', function () {
        do_search_campaign_contact();
    });

    $('#cc_contact_search_phone').off('keydown.ccsearch').on('keydown.ccsearch', function (ev) {
        if (ev.keyCode === 13) {
            ev.preventDefault();
            do_search_campaign_contact();
        }
    });

    $('#cc-contact-lookup-close, #cc-contact-lookup-overlay').off('click.ccsearch');
    $('#cc-contact-lookup-close').on('click.ccsearch', close_contact_lookup_modal);
    $('#cc-contact-lookup-overlay').on('click.ccsearch', function (ev) {
        if (ev.target === this) close_contact_lookup_modal();
    });

    $(document).off('keydown.ccsearch').on('keydown.ccsearch', function (ev) {
        if (ev.keyCode === 27 && $('#cc-contact-lookup-overlay').hasClass('is-open')) {
            close_contact_lookup_modal();
        }
    });
}

function open_contact_lookup_modal(subtitle)
{
    $('#cc-contact-lookup-subtitle').text(subtitle || '');
    $('#cc-contact-lookup-overlay').addClass('is-open').attr('aria-hidden', 'false');
}

function close_contact_lookup_modal()
{
    $('#cc-contact-lookup-overlay').removeClass('is-open').attr('aria-hidden', 'true');
}

function escape_contact_html(text)
{
    return $('<div/>').text(text == null ? '' : String(text)).html();
}

function do_search_campaign_contact()
{
    var phone = $.trim($('#cc_contact_search_phone').val());
    if (phone.length < 4) {
        mostrar_mensaje_error(contactSearchI18n.min_digits || 'Informe pelo menos 4 dígitos para buscar');
        return;
    }

    var $btn = $('#btn_search_contact');
    $btn.prop('disabled', true);
    open_contact_lookup_modal(phone);
    $('#cc-contact-lookup-body').html(
        '<div class="cc-contact-lookup-loading">' +
        escape_contact_html(contactSearchI18n.searching || 'Buscando...') +
        '</div>'
    );

    var postData = {
        menu:       module_name,
        rawmode:    'yes',
        action:     'searchContact',
        phone:      phone
    };
    if (estadoCliente.campaign_id) {
        postData.campaign_id = estadoCliente.campaign_id;
    }

    $.post('index.php?menu=' + module_name + '&rawmode=yes', postData, function (respuesta) {
        verificar_error_session(respuesta);
        $btn.prop('disabled', false);

        if (respuesta.status === 'error') {
            $('#cc-contact-lookup-body').html(
                '<div class="cc-contact-lookup-empty">' + escape_contact_html(respuesta.message) + '</div>'
            );
            return;
        }
        if (respuesta.status === 'empty' || !respuesta.contacts || respuesta.contacts.length === 0) {
            $('#cc-contact-lookup-body').html(
                '<div class="cc-contact-lookup-empty">' +
                escape_contact_html(respuesta.message || 'Nenhum contato encontrado') +
                '</div>'
            );
            return;
        }

        var countLabel = (contactSearchI18n.results || 'Resultado(s)') + ': ' + respuesta.contacts.length;
        $('#cc-contact-lookup-subtitle').text(phone + ' — ' + countLabel);
        $('#cc-contact-lookup-body').html(render_contact_lookup_results(respuesta.contacts));
    }, 'json').fail(function () {
        $btn.prop('disabled', false);
        $('#cc-contact-lookup-body').html(
            '<div class="cc-contact-lookup-empty">Erro de comunicação com o servidor.</div>'
        );
    });
}

function render_contact_lookup_results(contacts)
{
    var html = '';
    var i, c, j, a, f, statusText, dncText, lastCall;

    for (i = 0; i < contacts.length; i++) {
        c = contacts[i];
        statusText = c.status ? c.status : '—';
        dncText = c.dnc
            ? (contactSearchI18n.yes || 'Sim')
            : (contactSearchI18n.no || 'Não');
        lastCall = c.start_time || '—';
        if (c.end_time) lastCall += ' → ' + c.end_time;

        html += '<article class="cc-contact-card">';
        html += '<header class="cc-contact-card-head">';
        html += '<span class="cc-contact-card-phone">' + escape_contact_html(c.phone) + '</span>';
        html += '<span class="cc-contact-badge">' + escape_contact_html(c.campaign_name) + '</span>';
        html += '<span class="cc-contact-badge status">' + escape_contact_html(statusText) + '</span>';
        html += '</header>';

        html += '<div class="cc-contact-meta-grid">';
        html += contact_meta_cell(contactSearchI18n.campaign || 'Campanha', c.campaign_name);
        html += contact_meta_cell(contactSearchI18n.status || 'Status', statusText);
        html += contact_meta_cell(contactSearchI18n.retries || 'Tentativas', c.retries);
        html += contact_meta_cell(contactSearchI18n.dnc || 'DNC', dncText);
        if (c.agent) {
            html += contact_meta_cell(contactSearchI18n.agent || 'Agente', c.agent);
        }
        html += contact_meta_cell(contactSearchI18n.last_call || 'Última chamada', lastCall);
        if (c.duration != null) {
            html += contact_meta_cell(contactSearchI18n.duration || 'Duração', c.duration + 's');
        }
        if (c.failure_cause) {
            html += contact_meta_cell('Falha', c.failure_cause);
        }
        html += '</div>';

        if (c.attributes && c.attributes.length > 0) {
            html += '<h3 class="cc-contact-section-title">' +
                escape_contact_html(contactSearchI18n.attributes || 'Dados do contato') + '</h3>';
            html += '<div class="cc-contact-attr-list">';
            for (j = 0; j < c.attributes.length; j++) {
                a = c.attributes[j];
                html += '<div class="cc-contact-attr-item"><strong>' +
                    escape_contact_html(a.label) + '</strong><span>' +
                    escape_contact_html(a.value) + '</span></div>';
            }
            html += '</div>';
        }

        if (c.form_data && c.form_data.length > 0) {
            html += '<h3 class="cc-contact-section-title">' +
                escape_contact_html(contactSearchI18n.forms || 'Formulários') + '</h3>';
            html += '<div class="cc-contact-attr-list">';
            for (j = 0; j < c.form_data.length; j++) {
                f = c.form_data[j];
                html += '<div class="cc-contact-attr-item"><strong>' +
                    escape_contact_html(f.form + ' — ' + f.label) + '</strong><span>' +
                    escape_contact_html(f.value) + '</span></div>';
            }
            html += '</div>';
        }

        html += '</article>';
    }
    return html;
}

function contact_meta_cell(label, value)
{
    return '<div class="cc-contact-meta-item"><label>' + escape_contact_html(label) +
        '</label><span>' + escape_contact_html(value) + '</span></div>';
}
