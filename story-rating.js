(function (global) {
    'use strict';

    var state = {
        container: null,
        promptEl: null,
        bookId: 0,
        apiUrl: '',
        canSubmit: false,
        existingRating: 0,
        reviewerName: '',
        promptVisible: false,
        submitting: false,
        selectedRating: 0,
    };

    function getSavedName() {
        if (state.reviewerName) {
            return state.reviewerName;
        }
        try {
            return (global.localStorage && global.localStorage.getItem('scifables_reviewer_name')) || '';
        } catch (e) {
            return '';
        }
    }

    function persistName(name) {
        state.reviewerName = name;
        try {
            if (global.localStorage && name) {
                global.localStorage.setItem('scifables_reviewer_name', name);
            }
        } catch (e) {
            // Ignore storage errors
        }
    }

    function escapeHtml(text) {
        var div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }

    function tr(key, replace, fallback) {
        if (typeof global.SciFablesT === 'function') {
            var translated = global.SciFablesT(key, replace || {});
            if (translated && translated !== key) {
                return translated;
            }
        }
        return fallback || key;
    }

    function getSidebarEl() {
        return document.getElementById('pdf-quiz-sidebar');
    }

    function ensurePrompt() {
        if (state.promptEl) {
            return;
        }

        state.promptEl = document.createElement('div');
        state.promptEl.className = 'story-rating-prompt';
        state.promptEl.hidden = true;
        state.promptEl.setAttribute('role', 'region');
        state.promptEl.setAttribute('aria-label', tr('book.rate_story', null, 'Rate this story'));
        var initialName = getSavedName();
        state.promptEl.innerHTML =
            '<div class="story-rating-prompt-card">' +
            '  <h3 class="story-rating-prompt-title">' +
            escapeHtml(tr('book.rate_story', null, 'Rate this story')) +
            '</h3>' +
            '  <p class="story-rating-prompt-lead">' +
            escapeHtml(tr('book.rate_story_lead', null, 'Tap a star to rate it.')) +
            '</p>' +
            '  <div class="story-rating-name-wrap">' +
            '    <input type="text" class="form-control story-rating-name-input" maxlength="100" autocomplete="name" aria-label="' +
            escapeHtml(tr('book.review_name_label', null, 'Your name (required)')) +
            '" placeholder="' +
            escapeHtml(tr('book.review_name_placeholder', null, 'Enter your name')) +
            '" value="' +
            escapeHtml(initialName) +
            '">' +
            '  </div>' +
            '  <div class="story-rating-stars-input" role="radiogroup" aria-label="' +
            escapeHtml(tr('book.rating_aria', null, 'Story rating')) +
            '"></div>' +
            '  <div class="story-rating-save-wrap" hidden style="display:none">' +
            '    <button type="button" class="btn btn-primary btn-sm story-rating-save-btn">' +
            escapeHtml(tr('book.rating_save_btn', null, 'Save Rating')) +
            '</button>' +
            '  </div>' +
            '  <p class="story-rating-prompt-message" hidden aria-live="polite"></p>' +
            '</div>';

        var nameInput = state.promptEl.querySelector('.story-rating-name-input');
        var saveWrap = state.promptEl.querySelector('.story-rating-save-wrap');
        var saveBtn = state.promptEl.querySelector('.story-rating-save-btn');

        function handleSaveAttempt(rating) {
            if (rating <= 0) {
                return;
            }
            var enteredName = nameInput ? nameInput.value.trim() : '';
            if (!enteredName) {
                state.selectedRating = rating;
                paintStars(rating, false);
                if (saveWrap) {
                    saveWrap.hidden = false;
                    saveWrap.style.display = '';
                }
                setMessage(
                    tr('book.review_name_required', null, 'Please enter your name to save your rating.'),
                    true
                );
                if (nameInput) {
                    nameInput.focus();
                }
                return;
            }
            if (saveWrap) {
                saveWrap.hidden = true;
                saveWrap.style.display = 'none';
            }
            persistName(enteredName);
            submitRating(rating, enteredName);
        }

        if (nameInput) {
            nameInput.addEventListener('keydown', function (event) {
                if (event.key === 'Enter' && state.selectedRating > 0) {
                    event.preventDefault();
                    handleSaveAttempt(state.selectedRating);
                }
            });
        }

        if (saveBtn) {
            saveBtn.addEventListener('click', function () {
                handleSaveAttempt(state.selectedRating);
            });
        }

        var starsWrap = state.promptEl.querySelector('.story-rating-stars-input');
        for (var i = 1; i <= 5; i += 1) {
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'story-rating-star-btn';
            btn.setAttribute('data-rating', String(i));
            btn.setAttribute('aria-label', i + ' star' + (i === 1 ? '' : 's'));
            btn.innerHTML = '<span class="story-rating-star-icon" aria-hidden="true">★</span>';
            btn.addEventListener('click', function (event) {
                var rating = parseInt(event.currentTarget.getAttribute('data-rating') || '0', 10);
                if (rating > 0) {
                    handleSaveAttempt(rating);
                }
            });
            btn.addEventListener('mouseenter', function (event) {
                if (state.submitting) {
                    return;
                }
                var hoverRating = parseInt(event.currentTarget.getAttribute('data-rating') || '0', 10);
                paintStars(hoverRating, true);
            });
            btn.addEventListener('mouseleave', function () {
                if (state.submitting) {
                    return;
                }
                paintStars(state.selectedRating || state.existingRating, false);
            });
            starsWrap.appendChild(btn);
        }

        var sidebarEl = getSidebarEl();
        if (sidebarEl && state.container && state.container.id === 'pdf-reader') {
            sidebarEl.appendChild(state.promptEl);
            return;
        }

        if (state.container) {
            state.container.appendChild(state.promptEl);
        }
    }

    function paintStars(rating, isHover) {
        if (!state.promptEl) {
            return;
        }

        var buttons = state.promptEl.querySelectorAll('.story-rating-star-btn');
        buttons.forEach(function (btn) {
            var value = parseInt(btn.getAttribute('data-rating') || '0', 10);
            btn.classList.toggle('is-active', value <= rating);
            btn.classList.toggle('is-hover', isHover && value <= rating);
        });
    }

    function setMessage(text, isError) {
        if (!state.promptEl) {
            return;
        }

        var messageEl = state.promptEl.querySelector('.story-rating-prompt-message');
        if (!messageEl) {
            return;
        }

        if (!text) {
            messageEl.hidden = true;
            messageEl.textContent = '';
            messageEl.classList.remove('is-error');
            return;
        }

        messageEl.hidden = false;
        messageEl.textContent = text;
        messageEl.classList.toggle('is-error', !!isError);
    }

    function showPrompt() {
        if (state.promptVisible || !state.promptEl) {
            return;
        }

        ensurePrompt();
        state.promptVisible = true;
        state.promptEl.hidden = false;

        var sidebarEl = getSidebarEl();
        if (sidebarEl && state.container && state.container.id === 'pdf-reader') {
            sidebarEl.classList.add('has-rating-prompt');
        }

        if (!state.canSubmit) {
            setMessage(tr('book.rating_locked', null, 'This story must be unlocked before you can rate it.'), true);
            return;
        }

        if (state.existingRating > 0) {
            state.selectedRating = state.existingRating;
            paintStars(state.existingRating, false);
            setMessage(tr('book.rating_thanks_update', null, 'Thanks! Tap a star to update your rating.'));
        }
    }

    function starsHtml(rating) {
        var rounded = Math.max(0, Math.min(5, Math.round(Number(rating) || 0)));
        var html = '<span class="stars-display" aria-hidden="true">';
        for (var i = 1; i <= 5; i += 1) {
            html +=
                '<span class="star ' +
                (i <= rounded ? 'star-filled' : 'star-empty') +
                '">★</span>';
        }
        html += '</span>';
        return html;
    }

    function updateBookPageRating(summary) {
        if (!summary || !summary.count) {
            return;
        }

        var summaryEl = document.querySelector('.book-rating-summary');
        if (!summaryEl) {
            return;
        }

        var avg = Number(summary.average) || 0;
        var count = Number(summary.count) || 0;
        var countLabel =
            count === 1
                ? tr('book.review_count_one', null, '1 review')
                : tr('book.review_count_many', { count: count }, count + ' reviews');

        summaryEl.innerHTML =
            '<p class="book-rating-line"><span class="book-rating-stars">' +
            starsHtml(avg) +
            '</span><span class="book-rating-text"><strong>' +
            avg.toFixed(1) +
            '</strong> ' +
            escapeHtml(tr('book.out_of_5', null, 'out of 5')) +
            ' · ' +
            escapeHtml(countLabel) +
            '</span></p>';
    }

    function syncReviewForm(rating, authorName) {
        var form = document.querySelector('.review-form');
        if (!form) {
            return;
        }

        if (authorName) {
            var nameField = form.querySelector('input[name="reviewer_name"]');
            if (nameField) {
                nameField.value = authorName;
            }
        }

        var input = form.querySelector('input[name="rating"][value="' + rating + '"]');
        if (input) {
            input.checked = true;
            input.removeAttribute('required');
            form.querySelectorAll('input[name="rating"]').forEach(function (radio) {
                radio.removeAttribute('required');
            });
        }

        var submitBtn = form.querySelector('button[type="submit"]');
        if (submitBtn) {
            submitBtn.textContent = tr('book.update_review', null, 'Update Review');
        }
    }

    function updateReviewsList(rating, wasUpdate, authorName) {
        var section = document.getElementById('reviews');
        if (!section) {
            return;
        }

        var empty = section.querySelector('.empty-state-inline');
        if (empty) {
            empty.remove();
        }

        var list = section.querySelector('.reviews-list');
        if (!list) {
            list = document.createElement('ul');
            list.className = 'reviews-list';
            section.appendChild(list);
        }

        var displayAuthor =
            (authorName && String(authorName).trim()) ||
            tr('book.review_author_anonymous', null, 'Reader');

        var itemHtml =
            '<li class="review-item" data-own-rating="1">' +
            '<div class="review-item-head">' +
            '<span class="review-item-stars">' +
            starsHtml(rating) +
            '</span>' +
            '<span class="review-item-author">' +
            escapeHtml(displayAuthor) +
            '</span>' +
            '</div>' +
            '<p class="review-item-text review-item-text-muted"><em>' +
            escapeHtml(tr('book.rated_only', null, 'Rated without a written review.')) +
            '</em></p>' +
            '</li>';

        var own = list.querySelector('[data-own-rating="1"]');
        if (own) {
            own.outerHTML = itemHtml;
            return;
        }

        if (wasUpdate) {
            var first = list.querySelector('.review-item');
            if (first) {
                var starsWrap = first.querySelector('.review-item-stars');
                var authorEl = first.querySelector('.review-item-author');
                if (starsWrap) {
                    starsWrap.innerHTML = starsHtml(rating);
                    if (authorEl) {
                        authorEl.textContent = displayAuthor;
                    }
                    first.setAttribute('data-own-rating', '1');
                    return;
                }
            }
        }

        list.insertAdjacentHTML('afterbegin', itemHtml);
    }

    function submitRating(rating, reviewerName) {
        if (!state.canSubmit || state.submitting || rating < 1 || rating > 5) {
            return;
        }

        var wasUpdate = state.existingRating > 0;
        state.submitting = true;
        state.selectedRating = rating;
        paintStars(rating, false);
        setMessage(tr('book.rating_saving', null, 'Saving your rating…'));

        fetch(state.apiUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
            },
            body: JSON.stringify({
                book_id: state.bookId,
                rating: rating,
                reviewer_name: reviewerName || '',
            }),
        })
            .then(function (response) {
                return response
                    .json()
                    .catch(function () {
                        return {
                            ok: false,
                            error: tr('book.rating_error', null, 'Could not save your rating.'),
                        };
                    })
                    .then(function (data) {
                        return { response: response, data: data };
                    });
            })
            .then(function (result) {
                var data = result.data || {};
                if (!result.response.ok || !data.ok) {
                    throw new Error(
                        data.error || tr('book.rating_error', null, 'Could not save your rating.')
                    );
                }

                var savedAuthor = data.author_name || reviewerName || '';
                if (savedAuthor) {
                    persistName(savedAuthor);
                }
                state.existingRating = rating;
                setMessage(data.message || tr('book.rating_thanks', null, 'Thank you for rating this story!'));
                updateBookPageRating(data.summary);
                updateReviewsList(rating, wasUpdate, savedAuthor);
                syncReviewForm(rating, savedAuthor);

                if (state.container) {
                    state.container.setAttribute('data-existing-rating', String(rating));
                }

                if (global.posthog) {
                    global.posthog.capture('story_rated', {
                        story_id: state.bookId,
                        rating: rating,
                        source: 'last_page_prompt',
                    });
                }
            })
            .catch(function (error) {
                setMessage(error.message || tr('book.rating_error', null, 'Could not save your rating.'), true);
            })
            .finally(function () {
                state.submitting = false;
            });
    }

    function placePromptOnPage(pageEl) {
        if (!state.promptEl || !pageEl || state.container.id === 'pdf-reader') {
            return;
        }

        if (state.promptEl.parentElement !== pageEl) {
            pageEl.appendChild(state.promptEl);
        }

        pageEl.classList.add('has-story-rating-prompt');
    }

    function observeLastPage(lastEl) {
        if (!lastEl || typeof IntersectionObserver === 'undefined') {
            showPrompt();
            return;
        }

        var observer = new IntersectionObserver(
            function (entries) {
                entries.forEach(function (entry) {
                    if (entry.isIntersecting) {
                        showPrompt();
                        observer.disconnect();
                    }
                });
            },
            { threshold: 0.35 }
        );
        observer.observe(lastEl);
    }

    function setupRevealTriggers() {
        if (!state.container) {
            return;
        }

        if (state.container.id === 'pdf-reader') {
            state.container.addEventListener('pdf-reader:ready', function (event) {
                var numPages = event.detail && event.detail.numPages ? event.detail.numPages : 0;
                var lastFrame = state.container.querySelector(
                    '.pdf-page-frame[data-page-number="' + numPages + '"]'
                );
                observeLastPage(lastFrame);
            });
            return;
        }

        var lastStoryPage = state.container.querySelector('.story-page:last-of-type');
        if (lastStoryPage) {
            placePromptOnPage(lastStoryPage);
        }
        observeLastPage(lastStoryPage);
    }

    function initStoryRating(container) {
        if (!container || container.dataset.ratingInit === '1') {
            return;
        }

        if (container.getAttribute('data-story-rating') !== '1') {
            return;
        }

        container.dataset.ratingInit = '1';
        state.container = container;
        state.bookId = parseInt(container.getAttribute('data-book-id') || '0', 10);
        state.apiUrl = container.getAttribute('data-rating-api') || '';
        state.canSubmit = container.getAttribute('data-can-submit') === '1';
        state.existingRating = parseInt(container.getAttribute('data-existing-rating') || '0', 10);
        state.reviewerName = (container.getAttribute('data-reviewer-name') || '').trim();

        if (!state.bookId || !state.apiUrl) {
            return;
        }

        ensurePrompt();
        setupRevealTriggers();
    }

    global.StoryRating = {
        initStoryRating: initStoryRating,
    };

    document.addEventListener('DOMContentLoaded', function () {
        var pdfReader = document.getElementById('pdf-reader');
        if (pdfReader) {
            initStoryRating(pdfReader);
        }

        var textContent = document.querySelector('.book-content-text[data-story-rating="1"]');
        if (textContent) {
            initStoryRating(textContent);
        }
    });
})(window);
