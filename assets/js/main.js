/**
 * Sweet Choice - Main Application JavaScript
 * Handles mobile nav, quantity controls, live price calculations, checkout interactions, and favorites.
 */

document.addEventListener('DOMContentLoaded', () => {
    // 0. Sync active website language to localStorage for cross-tab Mini Game updates
    try {
        const docLang = document.documentElement.getAttribute('lang');
        if (docLang === 'en' || docLang === 'ja') {
            localStorage.setItem('sweetchoice_lang', docLang);
        }
    } catch (e) {}

    // 1. Mobile Menu Toggle
    const mobileMenuBtn = document.querySelector('.mobile-menu-btn');
    const navLinks = document.querySelector('.nav-links');

    if (mobileMenuBtn && navLinks) {
        mobileMenuBtn.addEventListener('click', () => {
            navLinks.classList.toggle('active');
            mobileMenuBtn.classList.toggle('open');
        });
    }

    // 2. Quantity Controls (+ and - buttons)
    document.querySelectorAll('.qty-control').forEach(control => {
        const minusBtn = control.querySelector('.qty-minus');
        const plusBtn = control.querySelector('.qty-plus');
        const input = control.querySelector('.qty-input');

        if (minusBtn && plusBtn && input) {
            minusBtn.addEventListener('click', () => {
                let val = parseInt(input.value, 10) || 1;
                if (val > 1) {
                    input.value = val - 1;
                    input.dispatchEvent(new Event('change'));
                }
            });

            plusBtn.addEventListener('click', () => {
                let val = parseInt(input.value, 10) || 1;
                const max = parseInt(input.getAttribute('max'), 10) || 99;
                if (val < max) {
                    input.value = val + 1;
                    input.dispatchEvent(new Event('change'));
                }
            });
        }
    });

    // 3. Product Details - Live Price Calculator with Customizations
    const productForm = document.getElementById('product-order-form');
    if (productForm) {
        const basePrice = parseInt(productForm.getAttribute('data-base-price'), 10) || 0;
        const priceDisplay = document.getElementById('dynamic-total-price');
        const qtyInput = productForm.querySelector('.qty-input');
        const customRadios = productForm.querySelectorAll('.custom-radio');

        const customToggleBtn = document.getElementById('customization-toggle-btn');
        const customSection = document.getElementById('customization-section');
        const customBody = document.getElementById('customization-options-body');
        const customSummary = document.getElementById('customization-selected-summary');

        if (customToggleBtn && customBody) {
            customToggleBtn.addEventListener('click', () => {
                const isOpen = customBody.style.display !== 'none';
                customBody.style.display = isOpen ? 'none' : 'block';
                customToggleBtn.setAttribute('aria-expanded', isOpen ? 'false' : 'true');
                if (customSection) {
                    customSection.classList.toggle('is-open', !isOpen);
                }
            });
        }

        function updateProductTotal() {
            let extraTotal = 0;
            const selectedNames = [];
            customRadios.forEach(radio => {
                if (radio.checked) {
                    extraTotal += parseInt(radio.getAttribute('data-extra-price'), 10) || 0;
                    const optName = radio.getAttribute('data-option-name');
                    if (optName) selectedNames.push(optName);
                }
            });

            if (customSummary && selectedNames.length > 0) {
                customSummary.textContent = selectedNames.join(' / ');
            }

            const qty = parseInt(qtyInput ? qtyInput.value : 1, 10) || 1;
            const unitPrice = basePrice + extraTotal;
            const grandTotal = unitPrice * qty;

            if (priceDisplay) {
                priceDisplay.textContent = '¥' + grandTotal.toLocaleString('en-US');
            }
        }

        customRadios.forEach(radio => radio.addEventListener('change', updateProductTotal));
        if (qtyInput) qtyInput.addEventListener('change', updateProductTotal);
        updateProductTotal();
    }

    // 4. Checkout - Fulfillment Options (Dine-in, Store Pickup, Local Delivery), Dynamic Payments & Service Fee
    const checkoutForm = document.getElementById('checkout-form');
    if (checkoutForm) {
        const isJa = checkoutForm.getAttribute('data-lang') === 'ja';
        const fulfillmentRadios = checkoutForm.querySelectorAll('.fulfillment-radio');
        const fulfillmentCards = checkoutForm.querySelectorAll('.fulfillment-option-card');

        const dineInSection = document.getElementById('dine-in-details-section');
        const pickupSection = document.getElementById('pickup-details-section');
        const deliverySection = document.getElementById('delivery-details-section');
        const distanceSelect = document.getElementById('distance-tier-select');

        const fulfillmentDisplay = document.getElementById('checkout-fulfillment-display');
        const paymentDisplay = document.getElementById('checkout-payment-display');
        const serviceFeeRow = document.getElementById('checkout-service-fee-row');
        const serviceFeeDisplay = document.getElementById('checkout-service-fee');
        const deliveryFeeRow = document.getElementById('checkout-delivery-fee-row');
        const deliveryFeeDisplay = document.getElementById('checkout-delivery-fee');
        const grandTotalDisplay = document.getElementById('checkout-grand-total');

        const paymentPromptMsg = document.getElementById('payment-select-fulfillment-msg');
        const paymentMethodsList = document.getElementById('payment-methods-list');
        const paymentOptionLabels = checkoutForm.querySelectorAll('.payment-method-option');
        const paymentRadios = checkoutForm.querySelectorAll('.payment-method-radio');
        const cashUnavailableNote = document.getElementById('cash-unavailable-note');

        const cardPaymentForm = document.getElementById('card-payment-form');
        const onlinePaymentForm = document.getElementById('online-payment-form');
        const cashPaymentInfo = document.getElementById('cash-payment-info');

        const cardholderInput = document.getElementById('cardholder-name');
        const cardNumberInput = document.getElementById('card-number');
        const cardExpiryInput = document.getElementById('card-expiry');
        const cardCvvInput = document.getElementById('card-cvv');

        const providerCards = checkoutForm.querySelectorAll('.online-provider-card');
        const providerRadios = checkoutForm.querySelectorAll('.online-provider-radio');
        const providerSelectedBox = document.getElementById('online-provider-selected-box');
        const providerSelectedText = document.getElementById('online-provider-selected-text');

        const clientErrorBox = document.getElementById('checkout-client-error');
        const clientErrorList = document.getElementById('checkout-client-error-list');

        const baseSubtotal = parseInt(checkoutForm.getAttribute('data-subtotal'), 10) || 0;
        const customTotal = parseInt(checkoutForm.getAttribute('data-custom'), 10) || 0;
        const configuredServiceFee = parseInt(checkoutForm.getAttribute('data-service-fee'), 10) || 0;
        const gameDiscount = parseInt(checkoutForm.getAttribute('data-game-discount'), 10) || 0;

        const allowedByFulfillment = {
            dine_in: ['credit_card', 'online_pay', 'cash'],
            pickup: ['credit_card', 'online_pay'],
            delivery: ['credit_card', 'online_pay']
        };

        const fulfillmentLabels = {
            dine_in: checkoutForm.getAttribute('data-label-dine-in') || 'Dine-in',
            pickup: checkoutForm.getAttribute('data-label-pickup') || 'Store Pickup',
            delivery: checkoutForm.getAttribute('data-label-delivery') || 'Local Delivery',
            '': checkoutForm.getAttribute('data-label-not-selected') || 'Not selected'
        };

        const paymentMethodLabels = {
            credit_card: isJa ? 'クレジットカード / デビットカード' : 'Credit / Debit Card',
            online_pay: isJa ? 'オンライン決済' : 'Online Payment',
            cash: isJa ? '現金' : 'Cash',
            '': fulfillmentLabels['']
        };

        function getSelectedFulfillment() {
            const checked = checkoutForm.querySelector('.fulfillment-radio:checked');
            return checked ? checked.value : '';
        }

        function getSelectedPaymentMethod() {
            const checked = checkoutForm.querySelector('.payment-method-radio:checked:not(:disabled)');
            return checked ? checked.value : '';
        }

        function getSelectedOnlineProvider() {
            const checked = checkoutForm.querySelector('.online-provider-radio:checked:not(:disabled)');
            return checked ? checked.value : '';
        }

        function setSectionInputsEnabled(sectionEl, enabled) {
            if (!sectionEl) return;
            sectionEl.style.display = enabled ? 'block' : 'none';
            sectionEl.querySelectorAll('input, select, textarea').forEach(field => {
                field.disabled = !enabled;
            });
        }

        function updatePaymentSummaryDisplay() {
            if (!paymentDisplay) return;
            const method = getSelectedPaymentMethod();
            if (!method) {
                paymentDisplay.textContent = paymentMethodLabels[''];
                return;
            }
            let label = paymentMethodLabels[method] || method;
            if (method === 'online_pay') {
                const prov = getSelectedOnlineProvider();
                if (prov) {
                    label += ' (' + prov + ')';
                }
            }
            paymentDisplay.textContent = label;
        }

        function updatePaymentSubpanels() {
            const fulfillment = getSelectedFulfillment();
            const method = getSelectedPaymentMethod();

            paymentOptionLabels.forEach(lbl => {
                const radio = lbl.querySelector('.payment-method-radio');
                lbl.classList.toggle('selected', Boolean(radio && radio.checked && !radio.disabled));
            });

            const isCard = (method === 'credit_card');
            const isOnline = (method === 'online_pay');
            const isCash = (method === 'cash' && fulfillment === 'dine_in');

            if (cardPaymentForm) {
                cardPaymentForm.style.display = isCard ? 'block' : 'none';
                cardPaymentForm.querySelectorAll('input').forEach(inp => {
                    inp.disabled = !isCard;
                });
            }
            if (onlinePaymentForm) {
                onlinePaymentForm.style.display = isOnline ? 'block' : 'none';
                providerRadios.forEach(radio => {
                    radio.disabled = !isOnline;
                    if (!isOnline && radio.checked) {
                        radio.checked = false;
                    }
                });
            }
            if (cashPaymentInfo) {
                cashPaymentInfo.style.display = isCash ? 'block' : 'none';
            }

            updateOnlineProviderUI();
            updatePaymentSummaryDisplay();
        }

        function updateOnlineProviderUI() {
            const selectedProvider = getSelectedOnlineProvider();
            providerCards.forEach(card => {
                const radio = card.querySelector('.online-provider-radio');
                card.classList.toggle('active', Boolean(radio && radio.checked && !radio.disabled));
            });

            if (providerSelectedBox && providerSelectedText) {
                if (selectedProvider) {
                    providerSelectedText.textContent = '✓ ' + selectedProvider + ': Demo Payment Information';
                    providerSelectedBox.style.display = 'block';
                } else {
                    providerSelectedText.textContent = '';
                    providerSelectedBox.style.display = 'none';
                }
            }
            updatePaymentSummaryDisplay();
        }

        function updateAvailablePaymentMethods(fulfillment) {
            const hasFulfillment = Boolean(fulfillment && allowedByFulfillment[fulfillment]);

            if (paymentPromptMsg) {
                paymentPromptMsg.style.display = hasFulfillment ? 'none' : 'block';
            }
            if (paymentMethodsList) {
                paymentMethodsList.style.display = hasFulfillment ? 'block' : 'none';
            }

            const allowed = hasFulfillment ? allowedByFulfillment[fulfillment] : [];

            paymentOptionLabels.forEach(label => {
                const code = label.getAttribute('data-payment-code');
                const radio = label.querySelector('.payment-method-radio');
                const isAllowed = allowed.includes(code);

                label.style.display = isAllowed ? 'flex' : 'none';
                if (radio) {
                    radio.disabled = !isAllowed;
                    if (!isAllowed && radio.checked) {
                        radio.checked = false;
                    }
                }
            });

            if (cashUnavailableNote) {
                cashUnavailableNote.style.display = (fulfillment === 'pickup' || fulfillment === 'delivery') ? 'block' : 'none';
            }

            updatePaymentSubpanels();
        }

        function updateCheckoutTotals() {
            const fulfillment = getSelectedFulfillment();
            const isDelivery = fulfillment === 'delivery';

            // Service fee and delivery fee apply ONLY to Local Delivery
            const appliedServiceFee = isDelivery ? configuredServiceFee : 0;
            let deliveryFee = 0;

            if (isDelivery && distanceSelect) {
                const selectedOption = distanceSelect.options[distanceSelect.selectedIndex];
                deliveryFee = parseInt(selectedOption ? selectedOption.getAttribute('data-fee') : 0, 10) || 0;
            }

            if (fulfillmentDisplay) {
                fulfillmentDisplay.textContent = fulfillmentLabels[fulfillment] || fulfillmentLabels[''];
            }

            if (serviceFeeRow) {
                serviceFeeRow.style.display = isDelivery ? 'flex' : 'none';
            }
            if (serviceFeeDisplay) {
                serviceFeeDisplay.textContent = '¥' + appliedServiceFee.toLocaleString('en-US');
            }

            if (deliveryFeeRow) {
                deliveryFeeRow.style.display = isDelivery ? 'flex' : 'none';
            }
            if (deliveryFeeDisplay) {
                deliveryFeeDisplay.textContent = '¥' + deliveryFee.toLocaleString('en-US');
            }

            const grand = Math.max(0, baseSubtotal + customTotal + appliedServiceFee + deliveryFee - gameDiscount);
            if (grandTotalDisplay) {
                grandTotalDisplay.textContent = '¥' + grand.toLocaleString('en-US');
            }
        }

        function syncFulfillmentUI() {
            const fulfillment = getSelectedFulfillment();

            fulfillmentCards.forEach(card => {
                const cardType = card.getAttribute('data-fulfillment');
                card.classList.toggle('active', cardType === fulfillment);
            });

            setSectionInputsEnabled(dineInSection, fulfillment === 'dine_in');
            setSectionInputsEnabled(pickupSection, fulfillment === 'pickup');
            setSectionInputsEnabled(deliverySection, fulfillment === 'delivery');

            updateAvailablePaymentMethods(fulfillment);
            updateCheckoutTotals();
        }

        fulfillmentRadios.forEach(radio => {
            radio.addEventListener('change', () => {
                hideClientErrors();
                syncFulfillmentUI();
            });
        });

        fulfillmentCards.forEach(card => {
            card.addEventListener('click', () => {
                const radio = card.querySelector('.fulfillment-radio');
                if (radio && !radio.checked) {
                    radio.checked = true;
                    hideClientErrors();
                    syncFulfillmentUI();
                }
            });
        });

        paymentRadios.forEach(radio => {
            radio.addEventListener('change', () => {
                hideClientErrors();
                updatePaymentSubpanels();
            });
        });

        paymentOptionLabels.forEach(label => {
            label.addEventListener('click', (e) => {
                const radio = label.querySelector('.payment-method-radio');
                if (!radio || radio.disabled) {
                    e.preventDefault();
                    return;
                }
                if (!radio.checked) {
                    radio.checked = true;
                    hideClientErrors();
                    updatePaymentSubpanels();
                }
            });
        });

        providerRadios.forEach(radio => {
            radio.addEventListener('change', () => {
                hideClientErrors();
                updateOnlineProviderUI();
            });
        });

        providerCards.forEach(card => {
            card.addEventListener('click', (e) => {
                const radio = card.querySelector('.online-provider-radio');
                if (!radio || radio.disabled) {
                    e.preventDefault();
                    return;
                }
                if (!radio.checked) {
                    radio.checked = true;
                    hideClientErrors();
                    updateOnlineProviderUI();
                }
            });
        });

        if (distanceSelect) {
            distanceSelect.addEventListener('change', updateCheckoutTotals);
        }

        // Input formatting helpers for Credit / Debit Card fields
        if (cardNumberInput) {
            cardNumberInput.addEventListener('input', () => {
                const digits = cardNumberInput.value.replace(/\D/g, '').slice(0, 16);
                cardNumberInput.value = digits.replace(/(\d{4})(?=\d)/g, '$1 ');
            });
        }

        if (cardExpiryInput) {
            cardExpiryInput.addEventListener('input', () => {
                const digits = cardExpiryInput.value.replace(/\D/g, '').slice(0, 4);
                if (digits.length >= 3) {
                    cardExpiryInput.value = digits.slice(0, 2) + '/' + digits.slice(2);
                } else {
                    cardExpiryInput.value = digits;
                }
            });
        }

        if (cardCvvInput) {
            cardCvvInput.addEventListener('input', () => {
                cardCvvInput.value = cardCvvInput.value.replace(/\D/g, '').slice(0, 4);
            });
        }

        function hideClientErrors() {
            if (clientErrorBox) clientErrorBox.style.display = 'none';
            if (clientErrorList) clientErrorList.innerHTML = '';
            checkoutForm.querySelectorAll('.input-error').forEach(el => el.classList.remove('input-error'));
        }

        function showClientErrors(messages) {
            if (!clientErrorBox || !clientErrorList) return;
            clientErrorList.innerHTML = '';
            messages.forEach(msg => {
                const li = document.createElement('li');
                li.textContent = msg;
                clientErrorList.appendChild(li);
            });
            clientErrorBox.style.display = 'block';
            clientErrorBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }

        // Client-side validation before submitting order
        checkoutForm.addEventListener('submit', (e) => {
            hideClientErrors();
            const errs = [];
            const fulfillment = getSelectedFulfillment();
            const paymentMethod = getSelectedPaymentMethod();

            // 1. Validate fulfillment option
            if (!fulfillment || !allowedByFulfillment[fulfillment]) {
                errs.push(isJa
                    ? 'お受け取り方法（店内・店頭受取・デリバリー）を選択してください。'
                    : 'Please select a fulfillment option (Dine-in, Store Pickup, or Local Delivery).');
            }

            // 2. Validate fulfillment-specific fields
            if (fulfillment === 'pickup') {
                const pDate = document.getElementById('pickup-date');
                const pTime = document.getElementById('pickup-time');
                if (!pDate || !pDate.value || !pTime || !pTime.value) {
                    errs.push(isJa
                        ? '店頭受取の日付と時間帯を選択してください。'
                        : 'Please select a pickup date and time slot.');
                    if (pDate && !pDate.value) pDate.classList.add('input-error');
                    if (pTime && !pTime.value) pTime.classList.add('input-error');
                }
            } else if (fulfillment === 'delivery') {
                const dDate = document.getElementById('delivery-date');
                const dTime = document.getElementById('delivery-time');
                const postal = document.getElementById('postal-code');
                const addr = document.getElementById('street-address');
                if (!dDate || !dDate.value || !dTime || !dTime.value) {
                    errs.push(isJa
                        ? '配達希望日と時間帯を選択してください。'
                        : 'Please select a delivery date and time slot.');
                }
                if (!postal || !postal.value.trim() || !addr || !addr.value.trim()) {
                    errs.push(isJa
                        ? '配達先の郵便番号とご住所を入力してください。'
                        : 'Please provide a full delivery postal code and street address.');
                    if (postal && !postal.value.trim()) postal.classList.add('input-error');
                    if (addr && !addr.value.trim()) addr.classList.add('input-error');
                }
            }

            // 3. Validate customer contact info
            const custName = document.getElementById('customer-name');
            const custEmail = document.getElementById('customer-email');
            const custPhone = document.getElementById('customer-phone');
            if (!custName || !custName.value.trim() || !custEmail || !custEmail.value.trim() || !custPhone || !custPhone.value.trim()) {
                errs.push(isJa
                    ? 'お名前、メールアドレス、お電話番号を入力してください。'
                    : 'Please fill in your name, email, and phone number.');
                if (custName && !custName.value.trim()) custName.classList.add('input-error');
                if (custEmail && !custEmail.value.trim()) custEmail.classList.add('input-error');
                if (custPhone && !custPhone.value.trim()) custPhone.classList.add('input-error');
            } else if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(custEmail.value.trim())) {
                errs.push(isJa
                    ? '有効なメールアドレスを入力してください。'
                    : 'Please enter a valid email address.');
                custEmail.classList.add('input-error');
            }

            // 4. Validate payment method
            if (!paymentMethod) {
                errs.push(isJa
                    ? 'お支払い方法を選択してください。'
                    : 'Please select a payment method.');
            } else if (fulfillment && !allowedByFulfillment[fulfillment].includes(paymentMethod)) {
                errs.push(isJa
                    ? '選択されたお受け取り方法では、このお支払い方法はご利用いただけません。'
                    : 'The selected payment method is not available for the chosen fulfillment option.');
            }

            // 5. Validate Credit / Debit Card fields
            if (paymentMethod === 'credit_card') {
                const holderVal = cardholderInput ? cardholderInput.value.trim() : '';
                const numVal = cardNumberInput ? cardNumberInput.value.replace(/[\s\-]+/g, '') : '';
                const expVal = cardExpiryInput ? cardExpiryInput.value.trim() : '';
                const cvvVal = cardCvvInput ? cardCvvInput.value.trim() : '';

                if (holderVal.length < 2) {
                    errs.push(isJa ? 'カード名義人を入力してください。' : 'Please enter the cardholder name.');
                    if (cardholderInput) cardholderInput.classList.add('input-error');
                }
                if (!/^\d{13,19}$/.test(numVal)) {
                    errs.push(isJa ? '有効なカード番号（13〜19桁の数字）を入力してください。' : 'Please enter a valid card number (13 to 19 digits).');
                    if (cardNumberInput) cardNumberInput.classList.add('input-error');
                }
                const expMatch = expVal.match(/^(0[1-9]|1[0-2])\/(\d{2})$/);
                if (!expMatch) {
                    errs.push(isJa ? '有効期限は MM/YY 形式で入力してください（例: 08/28）。' : 'Please enter a valid expiration date in MM/YY format (e.g. 08/28).');
                    if (cardExpiryInput) cardExpiryInput.classList.add('input-error');
                } else {
                    const expMonth = parseInt(expMatch[1], 10);
                    const expYear = 2000 + parseInt(expMatch[2], 10);
                    const now = new Date();
                    const curYear = now.getFullYear();
                    const curMonth = now.getMonth() + 1;
                    if (expYear < curYear || (expYear === curYear && expMonth < curMonth)) {
                        errs.push(isJa ? 'カードの有効期限が切れています。' : 'The card expiration date has passed.');
                        if (cardExpiryInput) cardExpiryInput.classList.add('input-error');
                    }
                }
                if (!/^\d{3,4}$/.test(cvvVal)) {
                    errs.push(isJa ? '有効なセキュリティコード（CVV：3〜4桁の数字）を入力してください。' : 'Please enter a valid CVV (3 or 4 digits).');
                    if (cardCvvInput) cardCvvInput.classList.add('input-error');
                }
            }

            // 6. Validate Online Payment Provider
            if (paymentMethod === 'online_pay') {
                const selectedProv = getSelectedOnlineProvider();
                if (!selectedProv) {
                    errs.push(isJa
                        ? 'オンライン決済サービス（PayPay、au PAY、Rakuten Pay）のいずれかを選択してください。'
                        : 'Please select an online payment provider (PayPay, au PAY, or Rakuten Pay).');
                }
            }

            if (errs.length > 0) {
                e.preventDefault();
                showClientErrors(errs);
            }
        });

        // Initialize UI state on page load
        syncFulfillmentUI();
    }

    // 5. Favorite Buttons Toggle (AJAX with fallback)
    document.querySelectorAll('.btn-favorite').forEach(btn => {
        btn.addEventListener('click', (e) => {
            e.preventDefault();
            const prodId = btn.getAttribute('data-product-id');
            if (!prodId) return;

            fetch(`api/favorites.php?action=toggle&product_id=${prodId}`)
                .then(r => r.json())
                .then(data => {
                    if (data.success) {
                        btn.classList.toggle('active', data.is_favorited);
                        const counter = document.querySelector('.fav-counter');
                        if (counter && data.total_count !== undefined) {
                            counter.textContent = data.total_count;
                        }
                    }
                })
                .catch(err => {
                    // Fallback to page navigation if API not ready
                    window.location.href = `favorites.php?toggle=${prodId}`;
                });
        });
    });

    // 6. Header Scroll Transition (Transparent at top to Solid frosted on scroll across all pages)
    const siteNavbar = document.querySelector('.site-navbar');
    if (siteNavbar) {
        const scrollThreshold = document.body.classList.contains('page-home') ? 40 : 10;
        const handleScroll = () => {
            if (window.scrollY > scrollThreshold) {
                siteNavbar.classList.add('scrolled');
            } else {
                siteNavbar.classList.remove('scrolled');
            }
        };
        window.addEventListener('scroll', handleScroll, { passive: true });
        window.addEventListener('pageshow', handleScroll, { passive: true });
        handleScroll();
    }

    // 7. Non-redirecting AJAX Add to Cart (applies consistently to all product cards,
    //    recommendation pages, and product detail forms)
    const isJaPage = document.documentElement.getAttribute('lang') === 'ja';
    let cartToastEl = null;
    let cartToastTimer = null;

    function showCartToast(message, isError = false) {
        if (!cartToastEl) {
            cartToastEl = document.createElement('div');
            cartToastEl.className = 'sc-cart-toast';
            cartToastEl.setAttribute('role', 'status');
            cartToastEl.setAttribute('aria-live', 'polite');
            document.body.appendChild(cartToastEl);
        }

        const viewCartLabel = isJaPage ? 'カートを見る' : 'View Cart';
        const icon = isError ? '⚠️' : '✓';

        cartToastEl.innerHTML = '';
        const iconSpan = document.createElement('span');
        iconSpan.className = 'sc-cart-toast-icon';
        iconSpan.textContent = icon;

        const textSpan = document.createElement('span');
        textSpan.className = 'sc-cart-toast-text';
        textSpan.textContent = message;

        cartToastEl.appendChild(iconSpan);
        cartToastEl.appendChild(textSpan);

        if (!isError) {
            const link = document.createElement('a');
            link.href = 'cart.php';
            link.className = 'sc-cart-toast-link';
            link.textContent = viewCartLabel;
            cartToastEl.appendChild(link);
        }

        cartToastEl.classList.toggle('error', isError);
        // Restart animation cleanly when adding multiple items back-to-back
        cartToastEl.classList.remove('show');
        void cartToastEl.offsetWidth;
        cartToastEl.classList.add('show');

        clearTimeout(cartToastTimer);
        cartToastTimer = setTimeout(() => {
            if (cartToastEl) {
                cartToastEl.classList.remove('show');
            }
        }, 3000);
    }

    function updateNavbarCartBadge(newCount) {
        const cartLink = document.querySelector('.site-navbar a.nav-btn-icon[href="cart.php"]');
        if (!cartLink) return;

        let badge = cartLink.querySelector('.badge-counter');
        if (newCount > 0) {
            if (!badge) {
                badge = document.createElement('span');
                badge.className = 'badge-counter';
                cartLink.appendChild(badge);
            }
            badge.textContent = String(newCount);
            badge.classList.remove('cart-badge-pop');
            void badge.offsetWidth;
            badge.classList.add('cart-badge-pop');
        } else if (badge) {
            badge.remove();
        }
    }

    document.addEventListener('submit', (e) => {
        const form = e.target;
        if (!(form instanceof HTMLFormElement)) return;

        const formAction = (form.getAttribute('action') || '').trim();
        if (!/(^|\/)cart\.php(\?.*)?$/i.test(formAction)) return;

        const actionInput = form.querySelector('input[name="action"]');
        if (!actionInput || (actionInput.value !== 'add' && actionInput.value !== 'add_bundle')) return;

        e.preventDefault();

        const submitBtn = form.querySelector('button[type="submit"], input[type="submit"]');
        if (submitBtn && submitBtn.disabled) return;

        const originalBtnText = submitBtn ? submitBtn.textContent : '';
        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.classList.add('is-adding');
        }

        const formData = new FormData(form);
        formData.set('ajax', '1');

        fetch(formAction, {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: formData
        })
            .then(res => res.json().then(data => ({ ok: res.ok, data })))
            .then(({ ok, data }) => {
                if (data && typeof data.cart_count === 'number') {
                    updateNavbarCartBadge(data.cart_count);
                }
                if (ok && data && data.success) {
                    const msg = data.message || (isJaPage ? 'カートに追加しました！' : 'Added to Cart Successfully!');
                    showCartToast(msg, false);
                } else {
                    const errMsg = (data && data.message) || (isJaPage ? 'カートに追加できませんでした。' : 'Could not add item to cart.');
                    showCartToast(errMsg, true);
                }
            })
            .catch(() => {
                // Fallback to standard form submit if network/JSON parsing fails
                form.submit();
            })
            .finally(() => {
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.classList.remove('is-adding');
                    if (originalBtnText) {
                        submitBtn.textContent = originalBtnText;
                    }
                }
            });
    });

    // 8. Product Reviews - Interactive 5-Star Post Rating, Review Form Toggle, Star Picker & Inline Edit
    const reviewPostStarsBar = document.querySelector('[data-review-post-stars]');
    const toggleReviewFormBtn = document.getElementById('toggle-review-form-btn');
    const reviewFormCard = document.getElementById('review-form');
    const closeReviewFormBtn = document.getElementById('close-review-form-btn');
    const cancelReviewFormBtn = document.getElementById('cancel-review-form-btn');
    const reviewRatingInput = document.getElementById('review-rating-input');
    const reviewSelectedSummary = document.getElementById('review-selected-summary');
    const reviewCreateForm = document.querySelector('[data-review-create-form]');
    const reviewCreateError = document.querySelector('[data-review-create-error]');

    function setReviewFormVisible(visible, focusTextarea = false) {
        if (!reviewFormCard) return;
        reviewFormCard.style.display = visible ? 'block' : 'none';
        if (toggleReviewFormBtn) {
            toggleReviewFormBtn.setAttribute('aria-expanded', visible ? 'true' : 'false');
        }
        if (visible) {
            reviewFormCard.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            if (focusTextarea) {
                const textarea = reviewFormCard.querySelector('textarea');
                if (textarea) textarea.focus();
            }
        }
    }

    if (reviewPostStarsBar) {
        const postStars = Array.from(reviewPostStarsBar.querySelectorAll('[data-post-star]'));
        const postLabel = document.querySelector('[data-review-post-label]');
        const guestPrompt = document.querySelector('[data-review-guest-prompt]');
        const isLoggedIn = reviewPostStarsBar.getAttribute('data-logged-in') === '1';
        const hasReviewed = reviewPostStarsBar.getAttribute('data-has-reviewed') === '1';
        const userReviewId = reviewPostStarsBar.getAttribute('data-user-review-id') || '0';
        let selectedPostRating = parseInt(reviewPostStarsBar.getAttribute('data-initial-rating'), 10) || 0;

        function paintPostStars(activeRating, isHover = false) {
            postStars.forEach(btn => {
                const val = parseInt(btn.getAttribute('data-post-star'), 10) || 0;
                btn.classList.toggle('is-selected', !isHover && activeRating > 0 && val <= activeRating);
                btn.classList.toggle('is-hovered', isHover && activeRating > 0 && val <= activeRating);
            });
        }

        function selectPostRating(rating, openForm = true) {
            if (!isLoggedIn) {
                if (guestPrompt) {
                    guestPrompt.style.display = 'inline-flex';
                }
                return;
            }

            const safeRating = Math.max(1, Math.min(5, parseInt(rating, 10) || 0));
            selectedPostRating = safeRating;

            postStars.forEach(btn => {
                const val = parseInt(btn.getAttribute('data-post-star'), 10) || 0;
                btn.setAttribute('aria-checked', val === safeRating ? 'true' : 'false');
            });
            paintPostStars(safeRating, false);

            // If user already submitted a review, open their inline edit form pre-filled with the clicked rating
            if (hasReviewed) {
                const ownCard = document.querySelector(`[data-review-card="${userReviewId}"]`);
                if (ownCard) {
                    const viewEl = ownCard.querySelector('[data-review-view]');
                    const editForm = ownCard.querySelector('[data-review-edit-form]');
                    if (viewEl && editForm) {
                        viewEl.style.display = 'none';
                        editForm.style.display = 'block';
                        const targetStarBtn = editForm.querySelector(`[data-star-value="${safeRating}"]`);
                        if (targetStarBtn) targetStarBtn.click();
                        editForm.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    }
                }
                if (postLabel) {
                    postLabel.textContent = isJaPage
                        ? `選択中の評価：★${safeRating}（${safeRating} / 5）— 下のフォームで保存してください`
                        : `Selected Rating: ${safeRating} / 5 — Save your updated review below`;
                }
                return;
            }

            if (reviewRatingInput) {
                reviewRatingInput.value = String(safeRating);
            }
            if (reviewCreateError) {
                reviewCreateError.style.display = 'none';
            }
            if (postLabel) {
                postLabel.textContent = isJaPage
                    ? `選択中の評価：★${safeRating}（${safeRating} / 5）`
                    : `Selected Rating: ${safeRating} / 5`;
            }
            if (reviewSelectedSummary) {
                reviewSelectedSummary.textContent = isJaPage
                    ? `選択中の評価：★${safeRating}（${safeRating} / 5）`
                    : `Selected Rating: ★${safeRating} (${safeRating} / 5)`;
                reviewSelectedSummary.classList.add('has-rating');
            }
            if (openForm) {
                setReviewFormVisible(true, false);
            }
        }

        postStars.forEach(btn => {
            btn.addEventListener('click', () => {
                selectPostRating(btn.getAttribute('data-post-star'), true);
            });
            btn.addEventListener('mouseenter', () => {
                paintPostStars(parseInt(btn.getAttribute('data-post-star'), 10) || 0, true);
            });
            btn.addEventListener('keydown', (e) => {
                if (e.key === 'ArrowRight' || e.key === 'ArrowUp') {
                    e.preventDefault();
                    selectPostRating(Math.min(5, selectedPostRating + 1), true);
                } else if (e.key === 'ArrowLeft' || e.key === 'ArrowDown') {
                    e.preventDefault();
                    selectPostRating(Math.max(1, selectedPostRating - 1), true);
                }
            });
        });

        reviewPostStarsBar.addEventListener('mouseleave', () => {
            paintPostStars(selectedPostRating, false);
        });
    }

    if (toggleReviewFormBtn && reviewFormCard) {
        toggleReviewFormBtn.addEventListener('click', () => {
            const isOpen = reviewFormCard.style.display !== 'none';
            setReviewFormVisible(!isOpen, !isOpen);
        });
    }
    if (closeReviewFormBtn) {
        closeReviewFormBtn.addEventListener('click', () => setReviewFormVisible(false));
    }
    if (cancelReviewFormBtn) {
        cancelReviewFormBtn.addEventListener('click', () => setReviewFormVisible(false));
    }

    if (reviewCreateForm) {
        reviewCreateForm.addEventListener('submit', (e) => {
            const ratingVal = reviewRatingInput ? parseInt(reviewRatingInput.value, 10) : 0;
            if (!(ratingVal >= 1 && ratingVal <= 5)) {
                e.preventDefault();
                if (reviewCreateError) {
                    reviewCreateError.textContent = isJaPage
                        ? '上の星（1〜5）をクリックして評価を選択してください。'
                        : 'Please click one of the 5 stars above to select your rating.';
                    reviewCreateError.style.display = 'block';
                }
                if (reviewPostStarsBar) {
                    reviewPostStarsBar.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }
            } else if (reviewCreateError) {
                reviewCreateError.style.display = 'none';
            }
        });
    }

    document.querySelectorAll('[data-star-picker]').forEach(picker => {
        const input = picker.querySelector('[data-star-input]');
        const buttons = Array.from(picker.querySelectorAll('[data-star-value]'));
        const label = picker.querySelector('[data-star-label]');
        if (!input || buttons.length === 0) return;

        function paintStars(activeVal, isHover = false) {
            buttons.forEach(btn => {
                const val = parseInt(btn.getAttribute('data-star-value'), 10) || 0;
                btn.classList.toggle('is-selected', !isHover && val <= activeVal);
                btn.classList.toggle('is-hovered', isHover && val <= activeVal);
            });
        }

        function setRating(val) {
            const safeVal = Math.max(1, Math.min(5, parseInt(val, 10) || 5));
            input.value = String(safeVal);
            buttons.forEach(btn => {
                const btnVal = parseInt(btn.getAttribute('data-star-value'), 10) || 0;
                btn.setAttribute('aria-checked', btnVal === safeVal ? 'true' : 'false');
            });
            paintStars(safeVal, false);
            if (label) {
                label.textContent = `${safeVal} / 5`;
            }
        }

        buttons.forEach(btn => {
            btn.addEventListener('click', () => {
                setRating(btn.getAttribute('data-star-value'));
            });
            btn.addEventListener('mouseenter', () => {
                paintStars(parseInt(btn.getAttribute('data-star-value'), 10) || 5, true);
            });
            btn.addEventListener('keydown', (e) => {
                const cur = parseInt(input.value, 10) || 5;
                if (e.key === 'ArrowRight' || e.key === 'ArrowUp') {
                    e.preventDefault();
                    setRating(Math.min(5, cur + 1));
                } else if (e.key === 'ArrowLeft' || e.key === 'ArrowDown') {
                    e.preventDefault();
                    setRating(Math.max(1, cur - 1));
                }
            });
        });

        picker.addEventListener('mouseleave', () => {
            paintStars(parseInt(input.value, 10) || 5, false);
        });

        setRating(input.value || 5);
    });

    document.querySelectorAll('[data-review-card]').forEach(card => {
        const viewEl = card.querySelector('[data-review-view]');
        const formEl = card.querySelector('[data-review-edit-form]');
        const openBtn = card.querySelector('[data-review-edit-open]');
        const cancelBtn = card.querySelector('[data-review-edit-cancel]');
        if (!viewEl || !formEl) return;

        if (openBtn) {
            openBtn.addEventListener('click', () => {
                viewEl.style.display = 'none';
                formEl.style.display = 'block';
                const textarea = formEl.querySelector('textarea');
                if (textarea) textarea.focus();
            });
        }
        if (cancelBtn) {
            cancelBtn.addEventListener('click', () => {
                formEl.style.display = 'none';
                viewEl.style.display = 'block';
            });
        }
    });
});
