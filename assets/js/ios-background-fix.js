/**
 * Fix background-attachment on iOS: swap .fixed-bg to .scroll-bg.
 *
 * Snippet 16. iOS Safari does not hold a fixed background still (it scrolls it
 * with the page), so the parallax sections get the plain scroll behaviour.
 *
 * iPadOS 13+ reports itself as a desktop Mac ("MacIntel") in the user agent, so
 * the UA test alone misses iPads; a Mac platform with more than one touch point
 * is an iPad.
 */
(function () {
	'use strict';

	function isIOS() {
		if (/iPad|iPhone|iPod/.test(navigator.userAgent)) {
			return true;
		}

		return navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1;
	}

	function applyScrollBgOnIOS() {
		if (!isIOS()) {
			return;
		}

		var fixedElements = document.querySelectorAll('.fixed-bg');
		fixedElements.forEach(function (element) {
			element.classList.add('scroll-bg');
		});
	}

	document.addEventListener('DOMContentLoaded', applyScrollBgOnIOS);
})();
