<?php

require_once dirname(__FILE__).'/../../../control_panel/libs/paloControlPanelACL.class.php';

class paloUserPlugin_panel_visibility extends paloSantoUserPluginBase
{
    private function _acl()
    {
        return new paloControlPanelACL($this->_pACL);
    }

    function userReport_labels()
    {
        return array(_tr('Panel visibility'));
    }

    function userReport_data($username, $id_user)
    {
        $acl = $this->_acl();
        if ($acl->isPanelAdmin($username)) {
            return array(_tr('Administrator (all resources)'));
        }

        $extensions = $acl->getAllowedExtensions($username);
        $queues = $acl->getAllowedQueues($username);
        $trunks = $acl->getAllowedTrunks($username);

        if (empty($extensions) && empty($queues) && empty($trunks)) {
            $own = trim($this->_pACL->getUserExtension($username));
            if ($own !== '') {
                return array(sprintf(_tr('Own extension only (%s)'), $own));
            }
            return array(_tr('No resources configured'));
        }

        $parts = array();
        if (!empty($extensions)) {
            $parts[] = count($extensions).' '._tr('extensions');
        }
        if (!empty($queues)) {
            $parts[] = count($queues).' '._tr('queues');
        }
        if (!empty($trunks)) {
            $parts[] = count($trunks).' '._tr('trunks');
        }
        return array(implode(', ', $parts));
    }

    function addFormElements($privileged)
    {
        return array();
    }

    function loadFormEditValues($username, $id_user)
    {
        if (isset($_POST['panel_acl_extensions']) || isset($_POST['panel_acl_queues']) || isset($_POST['panel_acl_trunks'])) {
            return;
        }

        $acl = $this->_acl();
        $_POST['panel_acl_extensions'] = $acl->getAllowedExtensions($username);
        $_POST['panel_acl_queues'] = $acl->getAllowedQueues($username);
        $_POST['panel_acl_trunks'] = $acl->getAllowedTrunks($username);
    }

    function fetchForm($smarty, $oForm, $local_templates_dir, $pvars)
    {
        if (!hasModulePrivilege($_SESSION['issabel_user'], 'userlist', 'editany')) {
            return '';
        }

        $acl = $this->_acl();
        $username = isset($pvars['name']) ? trim($pvars['name']) : '';

        $selectedExtensions = isset($_POST['panel_acl_extensions']) && is_array($_POST['panel_acl_extensions'])
            ? $_POST['panel_acl_extensions']
            : (($username !== '') ? $acl->getAllowedExtensions($username) : array());

        $selectedQueues = isset($_POST['panel_acl_queues']) && is_array($_POST['panel_acl_queues'])
            ? $_POST['panel_acl_queues']
            : (($username !== '') ? $acl->getAllowedQueues($username) : array());

        $selectedTrunks = isset($_POST['panel_acl_trunks']) && is_array($_POST['panel_acl_trunks'])
            ? $_POST['panel_acl_trunks']
            : (($username !== '') ? $acl->getAllowedTrunks($username) : array());

        $smarty->assign(array(
            'LBL_PANEL_VISIBILITY'      => _tr('Panel and reports visibility'),
            'LBL_PANEL_VISIBILITY_HELP' => _tr('Select which extensions, queues and trunks this user can see in the operator panel, call recordings and CDR reports. If nothing is selected, only the user own extension will be used when configured.'),
            'LBL_EXTENSIONS'            => _tr('Extensions'),
            'LBL_QUEUES'                => _tr('Queues'),
            'LBL_TRUNKS'                => _tr('Trunks'),
            'LBL_SEARCH'                => _tr('Search'),
            'LBL_SELECT_ALL'            => _tr('Select all'),
            'LBL_SELECT_NONE'           => _tr('Select none'),
            'PANEL_EXTENSIONS'          => $acl->listAvailableExtensions(),
            'PANEL_QUEUES'              => $acl->listAvailableQueues(),
            'PANEL_TRUNKS'              => $acl->listAvailableTrunks(),
            'SELECTED_EXTENSIONS'       => array_flip($selectedExtensions),
            'SELECTED_QUEUES'           => array_flip($selectedQueues),
            'SELECTED_TRUNKS'           => array_flip($selectedTrunks),
            'PANEL_USERNAME'            => $username,
        ));

        return $smarty->fetch("$local_templates_dir/new_panel_visibility.tpl");
    }

    function _saveVisibility($smarty, $username)
    {
        $extensions = isset($_POST['panel_acl_extensions']) && is_array($_POST['panel_acl_extensions'])
            ? $_POST['panel_acl_extensions']
            : array();
        $queues = isset($_POST['panel_acl_queues']) && is_array($_POST['panel_acl_queues'])
            ? $_POST['panel_acl_queues']
            : array();
        $trunks = isset($_POST['panel_acl_trunks']) && is_array($_POST['panel_acl_trunks'])
            ? $_POST['panel_acl_trunks']
            : array();

        $acl = $this->_acl();
        if (!$acl->saveUserVisibility($username, $extensions, $queues, $trunks)) {
            $smarty->assign(array(
                'mb_title'   => _tr('ERROR'),
                'mb_message' => $acl->errMsg,
            ));
            return false;
        }
        return true;
    }

    function runPostCreateUser($smarty, $username, $id_user)
    {
        return $this->_saveVisibility($smarty, $username);
    }

    function runPostUpdateUser($smarty, $username, $id_user, $privileged)
    {
        if (!$privileged) {
            return true;
        }
        return $this->_saveVisibility($smarty, $username);
    }
}
