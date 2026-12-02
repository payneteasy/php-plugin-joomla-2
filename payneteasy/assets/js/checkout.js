($ => {
	'use strict'

	var fields = 'credit_card_number card_printed_name expire_month expire_year cvv2'.split(' ')
	var selector = fields.map(name => '[data-pne-name="'+name+'"]').join(',')

	var checks = {
		credit_card_number: /^\d{12,19}$/,
		card_printed_name: /\S/,
		expire_month: /^(0?[1-9]|1[012])$/,
		expire_year: /^\d{4}$/,
		cvv2: /^\d{3,4}$/
	}

	function restore() {
		fields.forEach(name => {
			if (name == 'cvv2')
				return

			// Card fields are not kept in the browser
			sessionStorage.removeItem('pne_'+name)
		})
	}

	function luhnValid(s) {
		var sum = 0, parity = s.length % 2
		for (var i = 0; i < s.length; i++) {
			var d = Number(s[i])
			if (i % 2 == parity)
				if ((d *= 2) > 9)
					d -= 9
			sum += d
		}
		return sum % 10 == 0
	}

	function expiryNotPast() {
		var m = Number($('[data-pne-name="expire_month"]').val())
		var y = Number($('[data-pne-name="expire_year"]').val())
		var now = new Date()
		return y > now.getFullYear() || (y == now.getFullYear() && m >= now.getMonth() + 1)
	}

	function validateField($f) {
		var name = $f.attr('data-pne-name')
		var valid = checks[name].test($f.val())
			&& (name != 'credit_card_number' || luhnValid($f.val()))
			&& (name != 'expire_month' && name != 'expire_year' || expiryNotPast())
		$f.css('background-color', valid ? '' : '#FDD')
		return valid
	}

	$(document).on('input', selector, e => {
		var $f = $(e.target)
		validateField($f)
		var name = $f.attr('data-pne-name')
		if (name == 'expire_month')
			validateField($('[data-pne-name="expire_year"]'))
		if (name == 'expire_year')
			validateField($('[data-pne-name="expire_month"]'))
	})

	document.addEventListener('click', e => {
		if (!e.target.closest('#checkoutFormSubmit'))
			return

		var $fields = $(selector)
		if (!$fields.length)
			return

		var $invalid = $($.grep($fields, f => validateField($(f)), true)).first()
		if ($invalid.length) {
			e.preventDefault()
			e.stopImmediatePropagation()
			$invalid.trigger('focus')
			$invalid.get(0).scrollIntoView({ behavior: 'smooth', block: 'center' })
			return
		}

		// Only the confirmation of the order sends the card
		$fields.each((i, f) => f.setAttribute('name', f.getAttribute('data-pne-name')))
	}, true)

	restore()

	new MutationObserver(restore).observe(document.documentElement, { childList: true, subtree: true })
})(jQuery)
