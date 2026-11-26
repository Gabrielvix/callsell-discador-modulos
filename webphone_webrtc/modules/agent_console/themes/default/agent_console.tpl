{* vim: set expandtab tabstop=4 softtabstop=4 shiftwidth=4:
  Codificación: UTF-8
  +----------------------------------------------------------------------+
  | Issabel version 0.8                                                  |
  | http://www.issabel.org                                               |
  +----------------------------------------------------------------------+
  | Copyright (c) 2006 Palosanto Solutions S. A.                         |
  +----------------------------------------------------------------------+
  | The contents of this file are subject to the General Public License  |
  | (GPL) Version 2 (the "License"); you may not use this file except in |
  | compliance with the License. You may obtain a copy of the License at |
  | http://www.opensource.org/licenses/gpl-license.php                   |
  |                                                                      |
  | Software distributed under the License is distributed on an "AS IS"  |
  | basis, WITHOUT WARRANTY OF ANY KIND, either express or implied. See  |
  | the License for the specific language governing rights and           |
  | limitations under the License.                                       |
  +----------------------------------------------------------------------+
  | The Initial Developer of the Original Code is PaloSanto Solutions    |
  +----------------------------------------------------------------------+
  $Id: default.conf.php,v 1.1.1.1 2007/03/23 00:13:58 elandivar Exp $
*}
{* Incluir todas las bibliotecas y CSS necesarios *}
{foreach from=$LISTA_JQUERY_CSS item=CURR_ITEM}
    {if $CURR_ITEM[0] == 'css'}
<link rel="stylesheet" href='{$CURR_ITEM[1]}' />
    {/if}
    {if $CURR_ITEM[0] == 'js'}
<script type="text/javascript" src='{$CURR_ITEM[1]}'></script>
    {/if}
{/foreach}

{* Este DIV se usa para mostrar los mensajes de éxito *}
<div
    id="issabel-callcenter-info-message"
    class="ui-state-highlight ui-corner-all">
    <p>
        <span class="ui-icon ui-icon-info" style="float: left; margin-right: .3em;"></span>
        <span id="issabel-callcenter-info-message-text"></span>
    </p>
</div>
{* Este DIV se usa para mostrar los mensajes de error *}
<div
    id="issabel-callcenter-error-message"
    class="ui-state-error ui-corner-all">
    <p>
        <span class="ui-icon ui-icon-alert" style="float: left; margin-right: .3em;"></span>
        <span id="issabel-callcenter-error-message-text"></span>
    </p>
</div>
{* Marco principal de la consola de agente *}
<div id="issabel-callcenter-area-principal">
    {* Título con nombre del módulo *}
{if !$FRAMEWORK_TIENE_TITULO_MODULO}
    <div id="issabel-callcenter-titulo-consola" class="moduleTitle">&nbsp;<img src="{$icon}" border="0" align="absmiddle" alt="" />&nbsp;{$title}</div>
{/if}
	{* Estado del agente con número y nombre del agente *}
	<div id="issabel-callcenter-estado-agente" class="{$CLASS_ESTADO_AGENTE_INICIAL}">
	    <div id="issabel-callcenter-estado-agente-texto">{$TEXTO_ESTADO_AGENTE_INICIAL}</div>
        <div id="issabel-callcenter-cronometro">{$CRONOMETRO}</div>{* issabel-callcenter-cronometro *}
    </div>{* issabel-callcenter-estado-agente *}
    <div id="issabel-callcenter-wrap">
	    {* Los controles que aparecen en la parte superior de la interfaz *}
	    <div id="issabel-callcenter-controles">
	        <button id="btn_hangup" class="issabel-callcenter-boton-activo">{$BTN_COLGAR_LLAMADA}</button>
	        <button id="btn_togglebreak" class="{$CLASS_BOTON_BREAK}" >{$BTN_BREAK}</button>
	        <button id="btn_transfer" class="issabel-callcenter-boton-activo" >{$BTN_TRANSFER}</button>
            <button id="btn_agendar_llamada" {if $CALLINFO_CALLTYPE != 'outgoing'}disabled="disabled"{/if}>{$BTN_AGENDAR_LLAMADA}</button>
	        <button id="btn_guardar_formularios">{$BTN_GUARDAR_FORMULARIOS}</button>
{if $VIVO_VIABILIDADE_ENABLED}
	        <button id="btn_vivo_encerrar_sessao" type="button">{$BTN_VIVO_ENCERRAR_SESSAO}</button>
{/if}
{if $BTN_VTIGERCRM}
	        <button id="btn_vtigercrm" class="issabel-callcenter-boton-activo">{$BTN_VTIGERCRM}</button>
{/if}
	        <button id="btn_logout" class="issabel-callcenter-boton-activo">{$BTN_FINALIZAR_LOGIN}</button>
	        <div class="cc-contact-search-wrap" id="cc-contact-search-wrap">
	            <div class="cc-contact-search-field">
	                <input
	                    type="tel"
	                    id="cc_contact_search_phone"
	                    class="cc-contact-search-input"
	                    placeholder="{$LBL_SEARCH_CONTACT_PLACEHOLDER|escape:"html"}"
	                    maxlength="32"
	                    autocomplete="off"
	                    aria-label="{$LBL_SEARCH_CONTACT|escape:"html"}" />
	                <button type="button" id="btn_search_contact" class="cc-contact-search-btn" title="{$BTN_SEARCH_CONTACT|escape:"html"}">
	                    <span class="cc-contact-search-btn-icon" aria-hidden="true">&#128269;</span>
	                    <span class="cc-contact-search-btn-text">{$BTN_SEARCH_CONTACT}</span>
	                </button>
	            </div>
	        </div>
	    </div> {* issabel-callcenter-controles *}
	    {* El panel que aparece a la derecha como área principal del módulo *}
        
    	    <div id="issabel-callcenter-contenido">
                <div class="left-container" id="left-container">
    			{* Definición de las cejillas de información/script/formulario *}
    			<div id="issabel-callcenter-cejillas-contenido">
    			   <ul>
                       <li><a href="#issabel-callcenter-llamada-paneles">{$TAB_LLAMADA}</a></li>
                       {foreach from=$CUSTOM_PANELS item=HTML_PANEL}
                       <li><a href="#tabs-{$HTML_PANEL.panelname}">{$HTML_PANEL.title}</a></li>
                       {/foreach}
    			   </ul>
                    <div id="issabel-callcenter-llamada-paneles">
                        <div id="issabel-callcenter-llamada-paneles-izq" class="ui-layout-west">
                            <div class="ui-layout-center">
                                <fieldset class="ui-widget-content ui-corner-all cc-panel cc-panel-info">
                                    <legend><b>{$TAB_LLAMADA_INFO}</b></legend>
                                    <div id="issabel-callcenter-llamada-info">{$CONTENIDO_LLAMADA_INFORMACION}</div>
                                </fieldset>
                            </div>
                            <div class="ui-layout-south">
                                <fieldset class="ui-widget-content ui-corner-all cc-panel cc-panel-script">
                                    <legend><b>{$TAB_LLAMADA_SCRIPT}</b></legend>
                                    <div id="issabel-callcenter-llamada-script-wrapper">
                                        <div class="cc-script-highlights">
                                            <span class="cc-script-highlights-title">Pontos principais da venda</span>
                                            <ul>
                                                <li>Quebre o gelo, confirme nome e necessidade principal.</li>
                                                <li>Destaque o beneficio chave antes de falar preco.</li>
                                                <li>Confirme entendimento e trate objeções com clareza.</li>
                                                <li>Feche com proximo passo objetivo (venda, retorno ou agendamento).</li>
                                            </ul>
                                        </div>
                                        <div id="issabel-callcenter-llamada-script">{$CONTENIDO_LLAMADA_SCRIPT}</div>
                                    </div>
                                </fieldset>
                            </div>
                        </div>
                        <div class="ui-layout-center">
                            <fieldset class="ui-widget-content ui-corner-all cc-panel cc-panel-form">
                                <legend><b>{if $VIVO_VIABILIDADE_ENABLED}Viabilidade Vivo{else}{$TAB_LLAMADA_FORM}{/if}</b></legend>
                                <div id="issabel-callcenter-llamada-form">{$CONTENIDO_LLAMADA_FORMULARIO}</div>
                            </fieldset>
                        </div>
                    </div>
                    {foreach from=$CUSTOM_PANELS item=HTML_PANEL}
                    <div id="tabs-{$HTML_PANEL.panelname}">
                        {$HTML_PANEL.content}
                    </div>
                    {/foreach}
    			</div>{* issabel-callcenter-cejillas-contenido *}
                </div>
    		</div>{* issabel-callcenter-contenido *}
            
            {if $WEBPHONE_AVAILABLE}
            <div class="right-container webphone-drawer-closed" id="webphone-drawer">
                <button
                    id="webphone-fab"
                    type="button"
                    class="webphone-edge-toggle"
                    aria-controls="webPhonePosition"
                    aria-expanded="false"
                    title="Abrir telefone web">
                    <span class="webphone-edge-icon">☎</span>
                </button>
                <div class="webPhonePanel">
                    <div class="webPhonePosition" id="webPhonePosition">
                        <div class="webphone-header">
                            <dt>Telefone web</dt>
                            <button
                                id="webphone-close"
                                type="button"
                                class="webphone-close"
                                title="Fechar telefone web">×</button>
                        </div>
                        <iframe
                            id="webPhoneIframe"
                            title="Telefone web"
                            src="{$WEBPHONE_IFRAME_URL}"
                        ></iframe>
                    </div>
                </div>
            </div>
            {/if}


	</div>
</div>{* issabel-callcenter-area-principal *}
<div id="issabel-callcenter-seleccion-break" title="{$TITLE_BREAK_DIALOG}">
    <form>
        <select
            name="break_select"
            id="break_select"
            class="ui-button ui-widget ui-state-default ui-corner-all ui-button-text-only"
            style="width: 100%">{html_options options=$LISTA_BREAKS}
        </select>
    </form>
</div>{* issabel-callcenter-seleccion-break *}
<div id="issabel-callcenter-seleccion-transfer" title="{$TITLE_TRANSFER_DIALOG}">
    <form>
        <table border="0" cellpadding="0" style="width: 100%;">
            <tr>
                <td><input
                name="transfer_extension"
                id="transfer_extension"
                class="ui-widget-content ui-corner-all"
                style="width: 100%" /></td>
            </tr>
            <tr>
                <td>
                    <div align="center" id="transfer_type_radio">
                        <input type="radio" id="transfer_type_blind" name="transfer_type" value="blind" checked="checked"/><label for="transfer_type_blind">{$LBL_TRANSFER_BLIND}</label>
                        <input type="radio" id="transfer_type_attended" name="transfer_type" value="attended" /><label for="transfer_type_attended">{$LBL_TRANSFER_ATTENDED}</label>
                    </div>
                </td>
            </tr>
        </table>
    </form>
</div>{* issabel-callcenter-seleccion-transfer *}
<div id="issabel-callcenter-agendar-llamada" title="{$TITLE_SCHEDULE_CALL}">
	<div
	    id="issabel-callcenter-agendar-llamada-error-message"
	    class="ui-state-error ui-corner-all">
	    <p>
	        <span class="ui-icon ui-icon-alert" style="float: left; margin-right: .3em;"></span>
	        <span id="issabel-callcenter-agendar-llamada-error-message-text"></span>
	    </p>
	</div>
    <form>
        <table border="0" cellpadding="0" style="width: 100%;">
            <tr>
                <td><label style="display: table-cell;" for="schedule_new_phone"><b>{$LBL_CONTACTO_TELEFONO}:&nbsp;</b></label></td>
                <td><input
                    name="schedule_new_phone"
                    id="schedule_new_phone"
                    class="ui-widget-content ui-corner-all"
                    maxlength="64"
                    style="display: table-cell; width: 100%;"
                    value="{$TEXTO_CONTACTO_TELEFONO|escape:"html"}" /></td>
            </tr>
            <tr>
                <td><label style="display: table-cell;" for="schedule_new_name"><b>{$LBL_CONTACTO_NOMBRES}:&nbsp;</b></label></td>
                <td><input
                    name="schedule_new_name"
                    id="schedule_new_name"
                    class="ui-widget-content ui-corner-all"
                    maxlength="250"
                    style="display: table-cell; width: 100%;"
                    value="{$TEXTO_CONTACTO_NOMBRES|escape:"html"}" /></td>
            </tr>
        </table>
        <hr />
        <div align="center" id="schedule_radio" style="width: 100%">
            <input type="radio" id="schedule_type_campaign_end" name="schedule_type" value="campaign_end" checked="checked"/><label for="schedule_type_campaign_end">{$LBL_SCHEDULE_CAMPAIGN_END}</label>
            <input type="radio" id="schedule_type_bydate" name="schedule_type" value="bydate" /><label for="schedule_type_bydate">{$LBL_SCHEDULE_BYDATE}</label>
        </div>
        <br/>
        <table id="schedule_date" border="0" cellpadding="0" style="width: 100%;">
            <tr>
                <td><label for="schedule_date_start"><b>{$LBL_SCHEDULE_DATE_START}:&nbsp;</b></label></td>
                <td><input type="text" class="ui-widget-content ui-corner-all" name="schedule_date_start" id="schedule_date_start" /></td>
                <td><label for="schedule_date_end"><b>{$LBL_SCHEDULE_DATE_END}:&nbsp;</b></label></td>
                <td><input type="text" class="ui-widget-content ui-corner-all" name="schedule_date_end" id="schedule_date_end" /></td>
            </tr>
            <tr>
                <td><label><b>{$LBL_SCHEDULE_TIME_START}:&nbsp;</b></label></td>
                <td><select
                        name="schedule_time_start_hh"
                        id="schedule_time_start_hh"
                        class="ui-button ui-widget ui-state-default ui-corner-all ui-button-text-only">{html_options options=$SCHEDULE_TIME_HH}
                    </select>:<select
                        name="schedule_time_start_mm"
                        id="schedule_time_start_mm"
                        class="ui-button ui-widget ui-state-default ui-corner-all ui-button-text-only">{html_options options=$SCHEDULE_TIME_MM}
                    </select></td>
                <td><label><b>{$LBL_SCHEDULE_TIME_END}:&nbsp;</b></label></td>
                <td><select
                        name="schedule_time_end_hh"
                        id="schedule_time_end_hh"
                        class="ui-button ui-widget ui-state-default ui-corner-all ui-button-text-only">{html_options options=$SCHEDULE_TIME_HH}
                    </select>:<select
                        name="schedule_time_end_mm"
                        id="schedule_time_end_mm"
                        class="ui-button ui-widget ui-state-default ui-corner-all ui-button-text-only">{html_options options=$SCHEDULE_TIME_MM}
                    </select></td>
            </tr>
            <tr>
                <td colspan="4"><input type="checkbox" id="schedule_same_agent" name="schedule_same_agent" /><label for="schedule_same_agent">{$LBL_SCHEDULE_SAME_AGENT}</label></td>
            </tr>
        </table>
    </form>
</div>
{if $VIVO_VIABILIDADE_ENABLED}
<div id="cc-vivovendas-login-dialog" title="Vivo Vendas - Login" style="display:none;">
    <p id="cc-vivovendas-login-message" class="cc-vivovendas-login-message">
        Para consultar a viabilidade de link Vivo, conecte-se ao Vivo Vendas.
    </p>
</div>
{/if}
<div id="issabel-callcenter-disposition" title="{$TITLE_CALL_DISPOSITION|escape:"html"}">
    <div id="issabel-callcenter-disposition-error" class="ui-state-error ui-corner-all" style="display:none;">
        <p><span class="ui-icon ui-icon-alert" style="float:left;margin-right:.3em;"></span>
        <span id="issabel-callcenter-disposition-error-text"></span></p>
    </div>
    <form>
        <p class="letra12">{$LBL_CALL_DISPOSITION_HINT}</p>
        <table border="0" cellpadding="4" style="width:100%;">
            <tr>
                <td><label for="disposition_code"><b>{$LBL_CALL_DISPOSITION}:</b></label></td>
                <td><select id="disposition_code" class="ui-widget-content ui-corner-all" style="width:100%;"></select></td>
            </tr>
            <tr>
                <td valign="top"><label for="disposition_note"><b>{$LBL_CALL_DISPOSITION_NOTE}:</b></label></td>
                <td><textarea id="disposition_note" class="ui-widget-content ui-corner-all" rows="3" style="width:100%;"></textarea></td>
            </tr>
        </table>
    </form>
</div>
<div id="cc-contact-lookup-overlay" class="cc-contact-lookup-overlay" aria-hidden="true">
    <div class="cc-contact-lookup-modal" role="dialog" aria-modal="true" aria-labelledby="cc-contact-lookup-title">
        <header class="cc-contact-lookup-header">
            <div>
                <h2 id="cc-contact-lookup-title">{$TITLE_CONTACT_LOOKUP}</h2>
                <p id="cc-contact-lookup-subtitle" class="cc-contact-lookup-subtitle"></p>
            </div>
            <button type="button" id="cc-contact-lookup-close" class="cc-contact-lookup-close" title="{$BTN_CLOSE_CONTACT_LOOKUP|default:'Fechar'}">&times;</button>
        </header>
        <div id="cc-contact-lookup-body" class="cc-contact-lookup-body"></div>
    </div>
</div>
{literal}
<script type="text/javascript">
// Aplicar temas de jQueryUI a diversos elementos
$(document).ready(function() {
{/literal}
    apply_ui_styles({$APPLY_UI_STYLES});
    initialize_client_state({$INITIAL_CLIENT_STATE});
{literal}
});

</script>
{/literal}
