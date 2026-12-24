<?php
/**
 *  @author    PaynetEasy
 *  @copyright Copyright (C) 2007-2026 PaynetEasy
 *  @license   GNU General Public License version 2 or later; see LICENSE.txt
 */
/**
 * Generic field wrapper: VirtueMart's own vmconfig form renderer only prints
 * $field->label and $field->input (see administrator/components/com_
 * virtuemart/fields/formrenderer.php) — the standard description attribute
 * is never shown. This delegates to the real field type named by
 * 'fieldtype' (text, password, radio, checkbox, ...) for the actual input,
 * then appends the description itself so it ends up inside $field->input,
 * which the renderer does print.
 */

defined('_JEXEC') or die;

use Joomla\CMS\Form\FormHelper;
use Joomla\CMS\Language\Text;

class JFormFieldPnefield extends JFormField {
	protected function getLabel() {
		if (in_array(($name = (string)$this->element['name']), ['SANDBOX_END_POINT', 'LIVE_END_POINT']))  {
			$this->element['label'] = sprintf(Text::_($orig = (string)$this->element['label']), $this->form->getValue('IS_MULTICURR') ? 'Endpoint Group ID' : 'Endpoint ID');
			[ $ret, $this->element['label'] ] = [ parent::getLabel(), $orig ];
			return $ret;
		}

		return parent::getLabel();
	}

	protected function getInput() {
		$this->element['size'] = 38;

		$field = FormHelper::loadFieldType($this->element['fieldtype'] ?? 'text');

		// The control key is not put into the page: an empty field keeps the stored key
		$is_secret = (string)$this->element['fieldtype'] === 'password';
		$field->setup($this->element, $is_secret ? '' : $this->value, $this->group);
		if ($is_secret && (string)$this->value !== '')
			$field->hint = Text::_('PAYNETEASY_KEY_STORED_HINT');

		$cfg = $this->form->getData()->toArray()['params'];
		if (in_array(($name = (string)$this->element['name']), ['IS_LIVE','IS_MULTICURR']))
			[ $off_hidden, $on_hidden ] = $cfg[$name] ? [' style="display:none"',''] : ['',' style="display:none"'];

		$endpoint_label = $cfg['IS_MULTICURR'] ? 'Endpoint Group ID' : 'Endpoint ID';

		// Whether a key is saved: the key itself is not shown
		$key_status = !$is_secret ? ''
			: ((string)$this->value !== ''
				? '<div class="text-success"><small>'.Text::_('PAYNETEASY_KEY_SAVED').'</small></div>'
				: '<div class="text-danger"><small>'.Text::_('PAYNETEASY_KEY_NOT_SAVED').'</small></div>');

		return sprintf('%s%s<div class="text-muted"><small>%s</small></div>',
			$field->type == 'Checkbox'
				? '<label>'.$field->getInput().Text::_($this->element['label'].'_LABEL').'</label>'
				: $field->getInput(),
			$key_status,
			sprintf(Text::_($this->element['label'].'_DESC'), $off_hidden ?? '', $on_hidden ?? '', $endpoint_label ?? ''));
	}
}
