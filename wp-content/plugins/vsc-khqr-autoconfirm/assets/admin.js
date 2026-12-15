(function ($) {
	'use strict';
	var frame;
	$('#vsc-khqr-qr-pick').on('click', function (e) {
		e.preventDefault();
		if (!frame) {
			frame = wp.media({ title: 'Shop payment QR', button: { text: 'Use this QR' }, library: { type: 'image' }, multiple: false });
			frame.on('select', function () {
				var a = frame.state().get('selection').first().toJSON();
				$('#vsc-khqr-qr-id').val(a.id);
				$('#vsc-khqr-qr-preview').attr('src', (a.sizes && a.sizes.medium ? a.sizes.medium.url : a.url)).show();
			});
		}
		frame.open();
	});

	function show(lines, ok) {
		var $box = $('#vsc-khqr-tool-result').empty();
		(lines || []).forEach(function (l) {
			$('<div>').css({ padding: '4px 0', color: l[0] ? '#166534' : '#b91c1c', fontWeight: 600 })
				.text((l[0] ? '✓ ' : '✗ ') + l[1]).appendTo($box);
		});
		if (!lines || !lines.length) $box.text(ok ? 'Done.' : 'Failed.');
	}

	$('[data-vsc-khqr-action]').on('click', function (e) {
		e.preventDefault();
		var $b = $(this).prop('disabled', true);
		$('#vsc-khqr-tool-result').text('Working…');
		$.post(vscKhqrAdmin.ajax, { action: $b.data('vsc-khqr-action'), nonce: vscKhqrAdmin.nonce })
			.done(function (r) {
				if (r && r.success) show(r.data.lines, true);
				else show([[false, (r && r.data && r.data.message) || 'Failed.']]);
			})
			.fail(function () { show([[false, 'Request failed.']]); })
			.always(function () { $b.prop('disabled', false); });
	});
})(jQuery);
