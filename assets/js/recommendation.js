/**
 * Sweet Choice - AI Dessert Recommendation Frontend Controller
 * Manages interactive mood and flavor taste selection and two-step vertically stacked live recommendations.
 */
function initRecommendation() {
    const aiSection = document.getElementById('ai-recommendation-section');
    if (!aiSection) return;

    const moodPills = aiSection.querySelectorAll('.ai-mood-pill');
    const tastePills = aiSection.querySelectorAll('.ai-taste-pill');
    const findBtn = document.getElementById('ai-find-btn');
    const selectionCard = document.getElementById('ai-selection-card');
    const resultSection = document.getElementById('ai-result-section');
    const resultContainer = document.getElementById('ai-result-container');
    const chooseAgainBtn = document.getElementById('ai-choose-again-btn');

    // Localized text dictionary from data attributes
    const i18n = {
        viewDetails: aiSection.dataset.langViewDetails || 'Details',
        addToCart: aiSection.dataset.langAddToCart || 'Add to Cart',
        soldOut: aiSection.dataset.langSoldOut || 'Sold Out',
        loading: aiSection.dataset.langLoading || 'Analyzing flavor profiles & pairing desserts...',
        chooseAgain: aiSection.dataset.langChooseAgain || 'Choose Again',
        bestMatch: aiSection.dataset.langBestMatch || '★ Best Match',
        closeMatch: aiSection.dataset.langCloseMatch || '✦ Close Match',
        closeMatchNotice: aiSection.dataset.langCloseMatchNotice || 'No dessert matched both tags exactly, so here are our closest matches based on your selection.',
        showAll: aiSection.dataset.langShowAll || 'Show All Recommendations',
        noMatch: aiSection.dataset.langNoMatch || 'No desserts found matching this pairing. Try another mood or flavor!'
    };

    // Determine initial active mood & taste (pre-select from URL if returning from Your Sweet Matches)
    const urlParams = new URLSearchParams(window.location.search);
    const urlMood = urlParams.get('mood');
    const urlTaste = urlParams.get('taste');

    if (urlMood) {
        const matchedMoodPill = Array.from(moodPills).find(p => p.getAttribute('data-mood') === urlMood);
        if (matchedMoodPill) {
            moodPills.forEach(p => p.classList.remove('active'));
            matchedMoodPill.classList.add('active');
        }
    }
    if (urlTaste) {
        const matchedTastePill = Array.from(tastePills).find(p => p.getAttribute('data-taste') === urlTaste);
        if (matchedTastePill) {
            tastePills.forEach(p => p.classList.remove('active'));
            matchedTastePill.classList.add('active');
        }
    }

    let selectedMood = 'happy';
    let selectedTaste = 'cake';

    const initialActiveMood = aiSection.querySelector('.ai-mood-pill.active');
    if (initialActiveMood && initialActiveMood.getAttribute('data-mood')) {
        selectedMood = initialActiveMood.getAttribute('data-mood');
    }

    const initialActiveTaste = aiSection.querySelector('.ai-taste-pill.active');
    if (initialActiveTaste && initialActiveTaste.getAttribute('data-taste')) {
        selectedTaste = initialActiveTaste.getAttribute('data-taste');
    }

    let hasRevealed = false;

    // Mood pill selection
    moodPills.forEach(pill => {
        pill.addEventListener('click', () => {
            moodPills.forEach(p => p.classList.remove('active'));
            pill.classList.add('active');
            selectedMood = pill.getAttribute('data-mood');

            // If result is already revealed, highlight find button
            if (hasRevealed && findBtn) {
                findBtn.classList.add('pulse-ready');
            }
        });
    });

    // Taste pill selection
    tastePills.forEach(pill => {
        pill.addEventListener('click', () => {
            tastePills.forEach(p => p.classList.remove('active'));
            pill.classList.add('active');
            selectedTaste = pill.getAttribute('data-taste');

            // If result is already revealed, highlight find button
            if (hasRevealed && findBtn) {
                findBtn.classList.add('pulse-ready');
            }
        });
    });

    // Step 2 Trigger: Find My Perfect Dessert
    if (findBtn) {
        findBtn.addEventListener('click', (e) => {
            e.preventDefault();
            findBtn.classList.remove('pulse-ready');
            revealAndFetch();
        });
    }

    // "Choose Again" button action (scroll smoothly back to selection form)
    if (chooseAgainBtn) {
        chooseAgainBtn.addEventListener('click', (e) => {
            e.preventDefault();
            scrollToSelectionForm();
        });
    }

    function scrollToSelectionForm() {
        if (!selectionCard) return;
        selectionCard.scrollIntoView({ behavior: 'smooth', block: 'center' });
        selectionCard.classList.remove('ai-highlight-card');
        void selectionCard.offsetWidth; // force reflow for re-animation
        selectionCard.classList.add('ai-highlight-card');
        setTimeout(() => {
            selectionCard.classList.remove('ai-highlight-card');
        }, 1500);
    }

    function formatPrice(amount) {
        return '¥' + parseInt(amount, 10).toLocaleString('en-US');
    }

    function revealAndFetch() {
        if (!resultSection || !resultContainer) return;

        // Ensure result section is visible below the form
        resultSection.removeAttribute('hidden');
        resultSection.style.display = 'block';
        resultSection.classList.remove('ai-result-hidden');
        resultSection.classList.remove('ai-result-card-wrapper-animate');
        void resultSection.offsetWidth; // trigger reflow
        resultSection.classList.add('ai-result-card-wrapper-animate');
        hasRevealed = true;

        // Show loading state with clean minimal spinner
        resultContainer.innerHTML = `
            <div class="ai-prompt-placeholder">
                <div class="ai-loading-spinner" aria-hidden="true"></div>
                <p><strong>${escapeHtml(i18n.loading)}</strong></p>
            </div>
        `;

        // Smooth scroll to the recommendation result
        resultSection.scrollIntoView({ behavior: 'smooth', block: 'start' });

        // Fetch recommendations from API (remember the exact query so "Show All" reuses it)
        const queryMood = selectedMood;
        const queryTaste = selectedTaste;
        const apiUrl = `api/recommend.php?mood=${encodeURIComponent(queryMood)}&taste=${encodeURIComponent(queryTaste)}`;
        fetch(apiUrl)
            .then(res => {
                if (!res.ok) {
                    throw new Error(`HTTP error! status: ${res.status}`);
                }
                return res.json();
            })
            .then(data => {
                if (data.success && data.recommendations && data.recommendations.length > 0) {
                    renderRecommendations(data.recommendations, !!data.is_close_match, {
                        mood: queryMood,
                        taste: queryTaste,
                        totalCount: parseInt(data.total_count, 10) || data.recommendations.length
                    });
                } else {
                    resultContainer.innerHTML = `
                        <div class="ai-prompt-placeholder">
                            <p>${escapeHtml(i18n.noMatch)}</p>
                            <button type="button" class="btn btn-secondary btn-sm" style="margin-top:14px;" onclick="document.getElementById('ai-selection-card').scrollIntoView({behavior:'smooth',block:'center'})">
                                ${escapeHtml(i18n.chooseAgain)}
                            </button>
                        </div>
                    `;
                }
            })
            .catch(err => {
                console.error("AI Sommelier Error:", err);
                resultContainer.innerHTML = `
                    <div class="ai-prompt-placeholder">
                        <p>Could not retrieve recommendation at this time. Please try again.</p>
                        <button type="button" class="btn btn-secondary btn-sm" style="margin-top:14px;" onclick="document.getElementById('ai-find-btn').click()">
                            Try Again
                        </button>
                    </div>
                `;
            });
    }

    function renderRecommendations(items, isCloseMatch = false, query = {}) {
        resultContainer.innerHTML = '';
        const shownIds = new Set();

        if (isCloseMatch) {
            const notice = document.createElement('div');
            notice.style.cssText = 'grid-column: 1 / -1; background:#FFF8F0; border:1px solid #EED9C4; color:#7A5438; border-radius:10px; padding:10px 14px; font-size:0.86rem; margin-bottom:4px;';
            notice.textContent = i18n.closeMatchNotice;
            resultContainer.appendChild(notice);
        }

        items.forEach((item, index) => {
            const itemId = parseInt(item.id, 10);
            if (shownIds.has(itemId)) return;
            shownIds.add(itemId);
            resultContainer.appendChild(buildResultCard(item, index, isCloseMatch));
        });

        // Bottom action row: "Show All Recommendations" link to Your Sweet Matches page + "Choose Again"
        const bottomAction = document.createElement('div');
        bottomAction.classList.add('ai-bottom-actions');

        const totalCount = parseInt(query.totalCount, 10) || shownIds.size;
        if (query.mood && query.taste && totalCount > shownIds.size) {
            const showAllLink = document.createElement('a');
            showAllLink.href = `recommendations.php?mood=${encodeURIComponent(query.mood)}&taste=${encodeURIComponent(query.taste)}`;
            showAllLink.className = 'btn btn-primary ai-show-all-btn';
            showAllLink.textContent = i18n.showAll;
            bottomAction.appendChild(showAllLink);
        }

        const chooseAgain = document.createElement('button');
        chooseAgain.type = 'button';
        chooseAgain.className = 'btn btn-secondary btn-sm ai-choose-again-bottom';
        chooseAgain.textContent = '↺ ' + i18n.chooseAgain;
        chooseAgain.addEventListener('click', () => {
            scrollToSelectionForm();
        });
        bottomAction.appendChild(chooseAgain);

        resultContainer.appendChild(bottomAction);
    }

    function buildResultCard(item, index, isCloseMatch) {
            const card = document.createElement('div');
            card.classList.add('ai-result-card');
            if (index === 0) {
                card.classList.add('ai-result-primary');
            }

            const isSoldOut = item.availability === 'sold_out';
            const itemIsClose = isCloseMatch || item.match_type === 'close';
            let matchBadgeHtml = '';
            if (itemIsClose) {
                matchBadgeHtml = `<span class="badge" style="background:#FFF3E6; color:#8A562E; font-weight:700;">${escapeHtml(i18n.closeMatch)}</span>`;
            } else if (index === 0) {
                matchBadgeHtml = `<span class="badge" style="background:#FFF0F2; color:var(--color-deep-plum); font-weight:700;">${escapeHtml(i18n.bestMatch)}</span>`;
            }

            card.innerHTML = `
                <img src="../uploads/products/${escapeHtml(item.image)}" alt="${escapeHtml(item.name)}" class="ai-result-img" onerror="this.src='../assets/images/logo_banner.jpg'">
                <div class="ai-result-info">
                    <div>
                        <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:4px; gap:8px;">
                            <span class="product-category-tag">${escapeHtml(item.category_name)}</span>
                            ${matchBadgeHtml}
                        </div>
                        <h4 class="ai-result-name">
                            <a href="product.php?id=${item.id}" style="color:inherit; text-decoration:none;">${escapeHtml(item.name)}</a>
                        </h4>
                        <div class="ai-result-price">
                            ${item.is_on_sale ? `<span class="price-original" style="margin-right:6px;">${formatPrice(item.original_price)}</span><span class="price-discounted">${formatPrice(item.price)}</span> <span class="badge badge-discount" style="font-size:0.7rem; margin-left:4px;">-${item.sale_discount_percent}% OFF</span>` : formatPrice(item.price)}
                        </div>
                        ${item.description ? `<div class="ai-result-reason">${escapeHtml(item.description)}</div>` : ''}
                    </div>
                    <div class="ai-result-actions">
                        <a href="product.php?id=${item.id}" class="btn btn-secondary btn-sm">${escapeHtml(i18n.viewDetails)}</a>
                        ${!isSoldOut ? `
                            <form action="cart.php" method="POST" style="display:inline; margin:0;">
                                <input type="hidden" name="action" value="add">
                                <input type="hidden" name="product_id" value="${item.id}">
                                <input type="hidden" name="quantity" value="1">
                                <button type="submit" class="btn btn-primary btn-sm">${escapeHtml(i18n.addToCart)}</button>
                            </form>
                        ` : `<span class="badge badge-sold-out">${escapeHtml(i18n.soldOut)}</span>`}
                    </div>
                </div>
            `;
            return card;
    }

    function escapeHtml(str) {
        if (!str) return '';
        const div = document.createElement('div');
        div.innerText = str;
        return div.innerHTML;
    }
}

// Ensure execution whether loaded before or after DOMContentLoaded
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initRecommendation);
} else {
    initRecommendation();
}
