/**
 * Documentos legais — índice fixo; scroll dividido em faixas iguais por secção.
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var contentEl = document.getElementById('mpDocContent');
        var toc = document.getElementById('mpDocToc');
        var tocMobile = document.getElementById('mpDocTocMobile');
        var sections = Array.prototype.slice.call(document.querySelectorAll('.mp-doc-section'));
        var progressBar = document.getElementById('mpDocProgressBar');
        var topBtn = document.getElementById('mpDocTopBtn');
        var activeId = '';

        if (!sections.length) {
            return;
        }

        function resolveScrollRoot() {
            if (!contentEl) {
                return window;
            }
            var overflowY = window.getComputedStyle(contentEl).overflowY;
            if (overflowY === 'auto' || overflowY === 'scroll') {
                return contentEl;
            }
            return document.querySelector('.mp-support-main--doc')
                || document.querySelector('.mp-support-main')
                || window;
        }

        var scrollRoot = resolveScrollRoot();

        function getScrollMetrics() {
            if (scrollRoot === window) {
                var doc = document.documentElement;
                var max = doc.scrollHeight - window.innerHeight;
                return { top: window.scrollY, max: max > 0 ? max : 1 };
            }
            var maxRoot = scrollRoot.scrollHeight - scrollRoot.clientHeight;
            return { top: scrollRoot.scrollTop, max: maxRoot > 0 ? maxRoot : 1 };
        }

        /**
         * Divide o scroll total em N faixas iguais — uma por secção.
         * ratio ∈ [0, 1/n) → 0, [1/n, 2/n) → 1, …, [(n-1)/n, 1] → n-1
         */
        function indexFromScrollTop(top, max, count) {
            if (count <= 1) {
                return 0;
            }
            if (top <= 1) {
                return 0;
            }
            if (top >= max - 1) {
                return count - 1;
            }
            var ratio = top / max;
            return Math.min(count - 1, Math.max(0, Math.floor(ratio * count)));
        }

        function scrollTopForIndex(index, count, max) {
            if (count <= 1) {
                return 0;
            }
            index = Math.min(count - 1, Math.max(0, index));
            if (index === count - 1) {
                return max;
            }
            return (index / count) * max;
        }

        function sectionIndexById(id) {
            for (var i = 0; i < sections.length; i++) {
                if (sections[i].id === id) {
                    return i;
                }
            }
            return 0;
        }

        function scrollToSectionIndex(index) {
            var count = sections.length;
            var metrics = getScrollMetrics();
            var target = scrollTopForIndex(index, count, metrics.max);

            if (scrollRoot === window) {
                window.scrollTo({ top: target, behavior: 'smooth' });
                return;
            }
            scrollRoot.scrollTo({ top: target, behavior: 'smooth' });
        }

        function scrollTocLinkIntoView(link) {
            if (!link) {
                return;
            }
            var card = link.closest('.mp-doc-toc-card');
            if (!card) {
                link.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
                return;
            }
            var linkTop = link.offsetTop;
            var linkBottom = linkTop + link.offsetHeight;
            var viewTop = card.scrollTop;
            var viewBottom = viewTop + card.clientHeight;
            if (linkTop < viewTop + 6) {
                card.scrollTo({ top: Math.max(0, linkTop - 8), behavior: 'smooth' });
            } else if (linkBottom > viewBottom - 6) {
                card.scrollTo({ top: linkBottom - card.clientHeight + 8, behavior: 'smooth' });
            }
        }

        function setActive(id, force) {
            if (!id) {
                return;
            }
            if (!force && id === activeId) {
                return;
            }
            activeId = id;

            if (toc) {
                var activeLink = null;
                toc.querySelectorAll('a').forEach(function (link) {
                    var match = link.getAttribute('data-doc-section') === id;
                    link.classList.toggle('is-active', match);
                    if (match) {
                        activeLink = link;
                    }
                });
                scrollTocLinkIntoView(activeLink);
            }
            if (tocMobile && id) {
                tocMobile.value = '#' + id;
            }
        }

        function scrollTop() {
            if (scrollRoot === window) {
                window.scrollTo({ top: 0, behavior: 'smooth' });
                return;
            }
            scrollRoot.scrollTo({ top: 0, behavior: 'smooth' });
        }

        function updateActiveSection() {
            var metrics = getScrollMetrics();
            var idx = indexFromScrollTop(metrics.top, metrics.max, sections.length);
            setActive(sections[idx].id);
        }

        function updateScrollUi() {
            var metrics = getScrollMetrics();
            var pct = Math.min(100, Math.max(0, (metrics.top / metrics.max) * 100));

            if (progressBar) {
                progressBar.style.width = pct + '%';
            }
            if (topBtn) {
                topBtn.hidden = metrics.top < 400;
            }

            updateActiveSection();
        }

        if (toc) {
            toc.addEventListener('click', function (ev) {
                var link = ev.target.closest('a[data-doc-section]');
                if (!link) {
                    return;
                }
                ev.preventDefault();
                var id = link.getAttribute('data-doc-section');
                scrollToSectionIndex(sectionIndexById(id));
            });
        }

        if (tocMobile) {
            tocMobile.addEventListener('change', function () {
                var target = tocMobile.value;
                if (!target) {
                    return;
                }
                var el = document.querySelector(target);
                if (el) {
                    scrollToSectionIndex(sectionIndexById(el.id));
                }
            });
        }

        if (topBtn) {
            topBtn.addEventListener('click', scrollTop);
        }

        if (scrollRoot === window) {
            window.addEventListener('scroll', updateScrollUi, { passive: true });
        } else {
            scrollRoot.addEventListener('scroll', updateScrollUi, { passive: true });
        }

        window.addEventListener('resize', function () {
            updateScrollUi();
        }, { passive: true });

        setActive(sections[0].id, true);
        updateScrollUi();
    });
})();
