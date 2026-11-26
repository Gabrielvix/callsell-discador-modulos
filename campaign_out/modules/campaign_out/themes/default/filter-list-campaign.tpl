<table width="100%" border="0">

<tr>
 	<td align="right" class="letra12"><b>{$camp_name.LABEL}:</b></td>
 	<td width="14%" align="left"><input name='camp_name' id='camp_name'/></td>
    <td align="right"><input class="button" type="submit" name="filter" value="{$Filter}"/>
    <td align="right" class="letra12" width="20%" ><b>{$LABEL_CAMPAIGN_STATE}:</b></td>
    <td>{html_options name=cbo_estado id=cbo_estado options=$estados selected=$estado_sel onchange='submit();'}</td>
   
</tr>


</table>
