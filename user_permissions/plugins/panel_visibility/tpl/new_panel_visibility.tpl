<fieldset class="panel-visibility-fieldset">
    <legend><img src="images/call.png" width="22" height="22" />&nbsp;<b>{$LBL_PANEL_VISIBILITY}</b></legend>
    <p class="panel-visibility-help">{$LBL_PANEL_VISIBILITY_HELP}</p>

    <div class="panel-visibility-toolbar">
        <input type="text" id="panel-acl-search" placeholder="{$LBL_SEARCH}..." class="panel-acl-search-input" />
    </div>

    <div class="panel-visibility-columns">
        <div class="panel-visibility-column">
            <div class="panel-visibility-column-header">
                <h4>{$LBL_EXTENSIONS}</h4>
                <div>
                    <button type="button" class="button panel-acl-btn" data-action="select-all" data-target="panel-acl-extensions">{$LBL_SELECT_ALL}</button>
                    <button type="button" class="button panel-acl-btn" data-action="select-none" data-target="panel-acl-extensions">{$LBL_SELECT_NONE}</button>
                </div>
            </div>
            <div class="panel-acl-list" id="panel-acl-extensions">
                {foreach from=$PANEL_EXTENSIONS item=ext}
                <label class="panel-acl-item" data-label="{$ext.extension} {$ext.description|escape}">
                    <input type="checkbox" name="panel_acl_extensions[]" value="{$ext.extension|escape}"
                        {if isset($SELECTED_EXTENSIONS[$ext.extension])}checked="checked"{/if} />
                    <span><strong>{$ext.extension|escape}</strong> - {$ext.description|escape}</span>
                </label>
                {/foreach}
            </div>
        </div>

        <div class="panel-visibility-column">
            <div class="panel-visibility-column-header">
                <h4>{$LBL_QUEUES}</h4>
                <div>
                    <button type="button" class="button panel-acl-btn" data-action="select-all" data-target="panel-acl-queues">{$LBL_SELECT_ALL}</button>
                    <button type="button" class="button panel-acl-btn" data-action="select-none" data-target="panel-acl-queues">{$LBL_SELECT_NONE}</button>
                </div>
            </div>
            <div class="panel-acl-list" id="panel-acl-queues">
                {foreach from=$PANEL_QUEUES item=queue}
                <label class="panel-acl-item" data-label="{$queue.extension} {$queue.description|escape}">
                    <input type="checkbox" name="panel_acl_queues[]" value="{$queue.extension|escape}"
                        {if isset($SELECTED_QUEUES[$queue.extension])}checked="checked"{/if} />
                    <span><strong>{$queue.extension|escape}</strong> - {$queue.description|escape}</span>
                </label>
                {/foreach}
            </div>
        </div>

        <div class="panel-visibility-column">
            <div class="panel-visibility-column-header">
                <h4>{$LBL_TRUNKS}</h4>
                <div>
                    <button type="button" class="button panel-acl-btn" data-action="select-all" data-target="panel-acl-trunks">{$LBL_SELECT_ALL}</button>
                    <button type="button" class="button panel-acl-btn" data-action="select-none" data-target="panel-acl-trunks">{$LBL_SELECT_NONE}</button>
                </div>
            </div>
            <div class="panel-acl-list" id="panel-acl-trunks">
                {foreach from=$PANEL_TRUNKS item=trunk}
                <label class="panel-acl-item" data-label="{$trunk.label|escape} {$trunk.channel|escape}">
                    <input type="checkbox" name="panel_acl_trunks[]" value="{$trunk.trunkid|escape}"
                        {if isset($SELECTED_TRUNKS[$trunk.trunkid])}checked="checked"{/if} />
                    <span><strong>{$trunk.label|escape}</strong><br/><small>{$trunk.channel|escape}</small></span>
                </label>
                {/foreach}
            </div>
        </div>
    </div>
</fieldset>

{literal}
<style>
.panel-visibility-fieldset { margin-top: 10px; }
.panel-visibility-help { margin: 0 0 12px 0; color: #475569; font-size: 12px; line-height: 1.5; }
.panel-visibility-toolbar { display: flex; gap: 8px; align-items: center; margin-bottom: 10px; flex-wrap: wrap; }
.panel-acl-search-input { min-width: 220px; padding: 6px 10px; border: 1px solid #cbd5e1; border-radius: 6px; }
.panel-visibility-columns { display: grid; grid-template-columns: repeat(3, 1fr); gap: 16px; }
.panel-visibility-column-header { display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-bottom: 8px; flex-wrap: wrap; }
.panel-visibility-column h4 { margin: 0; font-size: 13px; color: #1e293b; }
.panel-acl-btn { font-size: 11px; padding: 4px 8px; }
.panel-acl-list {
    max-height: 260px; overflow: auto; border: 1px solid #dbeafe; border-radius: 8px;
    background: #f8fafc; padding: 8px;
}
.panel-acl-item {
    display: flex; align-items: flex-start; gap: 8px; padding: 6px 8px; margin-bottom: 4px;
    border-radius: 6px; cursor: pointer; font-size: 12px; line-height: 1.35;
}
.panel-acl-item small { color: #64748b; }
.panel-acl-item:hover { background: #e0ecff; }
.panel-acl-item.hidden { display: none; }
@media (max-width: 1100px) { .panel-visibility-columns { grid-template-columns: 1fr; } }
</style>
<script>
(function() {
    var search = document.getElementById('panel-acl-search');
    if (search) {
        search.addEventListener('input', function() {
            var q = this.value.toLowerCase();
            document.querySelectorAll('.panel-acl-item').forEach(function(item) {
                var label = (item.getAttribute('data-label') || '').toLowerCase();
                item.classList.toggle('hidden', q !== '' && label.indexOf(q) === -1);
            });
        });
    }
    document.querySelectorAll('.panel-acl-btn').forEach(function(btn) {
        btn.addEventListener('click', function() {
            var listId = this.getAttribute('data-target');
            var checked = this.getAttribute('data-action') === 'select-all';
            document.querySelectorAll('#' + listId + ' .panel-acl-item:not(.hidden) input[type=checkbox]').forEach(function(cb) {
                cb.checked = checked;
            });
        });
    });
})();
</script>
{/literal}
