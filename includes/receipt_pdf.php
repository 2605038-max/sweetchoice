<?php
/**
 * Sweet Choice - Zero-Dependency Pure-PHP Bakery Receipt PDF Generator (PDF 1.4)
 * Produces a clean, Sweet Choice Ginza branded A4 PDF receipt reflecting live database payment status
 * and the active website language (Japanese or English):
 * - Before cash confirmation: clearly displays PAYMENT PENDING & amount due at counter (never PAID).
 * - After confirmation: clearly displays PAID, PAYMENT COMPLETED, and actual payment date/time.
 * Supports both Latin (Helvetica / Times-Bold) and Japanese UTF-16BE text (HeiseiKakuGo-W5 / UniJIS-UCS2-H).
 */

class SweetChoiceReceiptPDF {
    private array $commands = [];
    private float $pageWidth = 595.28;
    private float $pageHeight = 841.89;

    /**
     * Return localized store address, phone, and business hours matching the site footer logic.
     */
    public static function getLocalizedShopMeta(PDO $pdo): array {
        $shopAddressSetting = trim((string)getShopSetting($pdo, 'shop_address', ''));
        $shopPhone = getShopSetting($pdo, 'shop_phone', '+81 3-5555-0199');
        $shopHoursSetting = trim((string)getShopSetting($pdo, 'business_hours_display', ''));

        $defaultAddresses = ['', 'Ginza 4-2-11, Chuo-ku, Tokyo 104-0061, Japan'];
        $defaultHours = ['', 'Mon - Sun: 10:00 AM - 8:00 PM', 'Mon–Sun: 10:00 AM – 8:00 PM', '10:00 AM - 8:00 PM'];

        $address = (isJapanese() || in_array($shopAddressSetting, $defaultAddresses, true))
            ? __('footer_store_address', isJapanese() ? '〒104-0061 東京都中央区銀座4丁目2-11' : 'Ginza 4-2-11, Chuo-ku, Tokyo 104-0061, Japan')
            : $shopAddressSetting;

        $hours = (isJapanese() || in_array($shopHoursSetting, $defaultHours, true))
            ? __('footer_business_hours_value', isJapanese() ? '月曜日～日曜日：10:00～20:00' : 'Mon–Sun: 10:00 AM – 8:00 PM')
            : $shopHoursSetting;

        return [
            'address' => $address,
            'phone'   => $shopPhone,
            'hours'   => $hours,
        ];
    }

    /**
     * Return localized display label for an order status string.
     */
    public static function formatOrderStatus(string $status): string {
        $statusKey = match ($status) {
            'Order Received'   => 'status_received',
            'Preparing'        => 'status_preparing',
            'Ready for Pickup' => 'status_ready_pickup',
            'Out for Delivery' => 'status_out_delivery',
            'Completed'        => 'status_completed',
            'Delivered'        => 'status_delivered',
            'Cancelled'        => 'status_cancelled',
            default            => '',
        };
        return $statusKey !== '' ? __($statusKey, $status) : $status;
    }

    /**
     * Dynamically localize a stored customization summary into the active language (read-only)
     * by matching group/option names from product_customizations when available.
     */
    public static function localizeCustomizationSummary(PDO $pdo, int $productId, ?string $summary): string {
        $summary = trim((string)$summary);
        if ($summary === '') {
            return $summary;
        }

        static $allCustomRows = null;
        if ($allCustomRows === null) {
            try {
                $stmt = $pdo->query("
                    SELECT product_id, group_name_en, group_name_ja, option_name_en, option_name_ja
                    FROM product_customizations
                    ORDER BY id ASC
                ");
                $allCustomRows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            } catch (Throwable $e) {
                $allCustomRows = [];
            }
        }

        // Prioritize rows matching this product first, then fallback to other catalog customization rows
        $orderedRows = [];
        $otherRows = [];
        foreach ($allCustomRows as $r) {
            if ((int)($r['product_id'] ?? 0) === $productId) {
                $orderedRows[] = $r;
            } else {
                $otherRows[] = $r;
            }
        }
        $rows = array_merge($orderedRows, $otherRows);

        $toJa = isJapanese();
        $groupMap = $toJa
            ? [
                'Size' => 'サイズ',
                'Flavor' => 'フレーバー',
                'Decoration' => 'デコレーション',
                'Message Plaque' => 'メッセージプレート',
                'Toppings' => 'トッピング',
                'Extra Topping' => 'トッピング',
                'Sweetness Level' => '甘さの調節',
                'Milk Choice' => 'ミルクの選択',
                'Serving Style' => '提供スタイル',
                'Sweetness & Milk' => '甘さとミルク',
            ]
            : [
                'サイズ' => 'Size',
                'フレーバー' => 'Flavor',
                'デコレーション' => 'Decoration',
                'メッセージプレート' => 'Message Plaque',
                'トッピング' => 'Toppings',
                '甘さの調節' => 'Sweetness Level',
                'ミルクの選択' => 'Milk Choice',
                '提供スタイル' => 'Serving Style',
                '甘さとミルク' => 'Sweetness & Milk',
            ];
        $optionExactMap = [];
        $optionBaseMap = $toJa
            ? [
                'Petite' => 'プチ',
                'Classic Medium' => 'ミディアム',
                'Grand Party' => 'グランデ',
                'Extra Fresh Berries' => '厳選イチゴ増量',
                'None' => 'なし',
            ]
            : [
                'プチ' => 'Petite',
                'ミディアム' => 'Classic Medium',
                'グランデ' => 'Grand Party',
                '厳選イチゴ増量' => 'Extra Fresh Berries',
                'なし' => 'None',
            ];

        foreach ($rows as $row) {
            $gSrc = trim((string)($toJa ? ($row['group_name_en'] ?? '') : ($row['group_name_ja'] ?? '')));
            $gDst = trim((string)($toJa ? ($row['group_name_ja'] ?? '') : ($row['group_name_en'] ?? '')));
            if ($gSrc !== '' && $gDst !== '' && !isset($groupMap[$gSrc])) {
                $groupMap[$gSrc] = $gDst;
            }

            $oSrc = trim((string)($toJa ? ($row['option_name_en'] ?? '') : ($row['option_name_ja'] ?? '')));
            $oDst = trim((string)($toJa ? ($row['option_name_ja'] ?? '') : ($row['option_name_en'] ?? '')));
            if ($oSrc !== '' && $oDst !== '') {
                if (!isset($optionExactMap[$oSrc])) {
                    $optionExactMap[$oSrc] = $oDst;
                }
                $srcBase = trim((string)preg_replace('/\s*[\(（].*$/u', '', $oSrc));
                $dstBase = trim((string)preg_replace('/\s*[\(（].*$/u', '', $oDst));
                if ($srcBase !== '' && $dstBase !== '' && mb_strlen($srcBase, 'UTF-8') >= 2 && !isset($optionBaseMap[$srcBase])) {
                    $optionBaseMap[$srcBase] = $dstBase;
                }
            }
        }

        // Split on " | " (live cart EN/JA), " ／ " (localized JA), or ", " (seeded format)
        if (str_contains($summary, ' | ')) {
            $parts = explode(' | ', $summary);
        } elseif (str_contains($summary, ' ／ ')) {
            $parts = explode(' ／ ', $summary);
        } else {
            $parts = explode(', ', $summary);
        }
        $translatedParts = [];

        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (preg_match('/^([^:：]+)\s*[:：]\s*(.+)$/u', $part, $m)) {
                $grp = trim($m[1]);
                $opt = trim($m[2]);

                $priceSuffix = '';
                if (preg_match('/^(.*?)\s*(\(\+[¥￥][0-9,]+\))$/u', $opt, $pm)) {
                    $opt = trim($pm[1]);
                    $priceSuffix = ' ' . $pm[2];
                }

                if (isset($groupMap[$grp])) {
                    $grp = $groupMap[$grp];
                }
                if (isset($optionExactMap[$opt])) {
                    $opt = $optionExactMap[$opt];
                } elseif (isset($optionBaseMap[$opt])) {
                    $opt = $optionBaseMap[$opt];
                }

                $sep = $toJa ? '：' : ': ';
                $translatedParts[] = $grp . $sep . $opt . $priceSuffix;
            } else {
                $translatedParts[] = $part;
            }
        }

        return implode($toJa ? ' ／ ' : ' | ', $translatedParts);
    }

    private function fmt(float $n): string {
        return number_format($n, 2, '.', '');
    }

    private function setFillRgb(float $r, float $g, float $b): void {
        $this->commands[] = sprintf('%.3F %.3F %.3F rg', $r / 255, $g / 255, $b / 255);
    }

    private function setStrokeRgb(float $r, float $g, float $b): void {
        $this->commands[] = sprintf('%.3F %.3F %.3F RG', $r / 255, $g / 255, $b / 255);
    }

    private function drawRect(float $x, float $yTop, float $w, float $h, string $mode = 'f', float $lineWidth = 0.8): void {
        $yBottom = $this->pageHeight - $yTop - $h;
        $this->commands[] = sprintf('%.2F w %s %s %s %s re %s', $lineWidth, $this->fmt($x), $this->fmt($yBottom), $this->fmt($w), $this->fmt($h), $mode);
    }

    private function drawLine(float $x1, float $yTop1, float $x2, float $yTop2, float $lineWidth = 0.7): void {
        $y1 = $this->pageHeight - $yTop1;
        $y2 = $this->pageHeight - $yTop2;
        $this->commands[] = sprintf('%.2F w %s %s m %s %s l S', $lineWidth, $this->fmt($x1), $this->fmt($y1), $this->fmt($x2), $this->fmt($y2));
    }

    private function hasNonAscii(string $text): bool {
        return (bool)preg_match('/[^\x20-\x7E]/', $text);
    }

    private function escapePdfAscii(string $text): string {
        // Normalize common typographic punctuation to clean WinAnsi equivalents when ASCII-only
        $text = str_replace(["\r", "\n", "\t"], ' ', $text);
        $text = str_replace(['—', '–', '•', '¥', 'é', 'É', 'â', 'Â'], ['-', '-', '-', 'JPY ', 'e', 'E', 'a', 'A'], $text);
        $text = preg_replace('/[^\x20-\x7E]/', '', $text) ?? '';
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
    }

    private function encodeUtf16BeHex(string $text): string {
        $text = str_replace(["\r", "\n", "\t"], ' ', $text);
        if (function_exists('mb_convert_encoding')) {
            $utf16 = mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');
        } elseif (function_exists('iconv')) {
            $utf16 = @iconv('UTF-8', 'UTF-16BE//IGNORE', $text) ?: '';
        } else {
            $utf16 = '';
            $len = strlen($text);
            for ($i = 0; $i < $len; $i++) {
                $utf16 .= "\x00" . $text[$i];
            }
        }
        return '<' . strtoupper(bin2hex($utf16)) . '>';
    }

    private function estimateCjkWidth(string $text, float $size): float {
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($chars)) {
            $charLen = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
            return $charLen * ($size * 0.85);
        }
        $width = 0.0;
        foreach ($chars as $ch) {
            // Matches CIDFont /W [1 95 500] for ASCII and /DW 1000 for full-width Japanese glyphs
            $width += (strlen($ch) === 1) ? ($size * 0.50) : ($size * 1.0);
        }
        return $width;
    }

    /**
     * Draw single-line text at (x, yTop) where yTop is baseline distance from top of page.
     * Supports left, center, or right alignment. Automatically uses CJK font F4 when Japanese characters appear.
     */
    private function drawText(string $text, float $x, float $yTop, float $size = 10.0, string $font = 'F1', string $align = 'left'): void {
        $text = trim(str_replace(["\r", "\n"], ' ', $text));
        if ($text === '') {
            return;
        }
        $y = $this->pageHeight - $yTop;
        $isCjk = $this->hasNonAscii($text);

        if (!$isCjk) {
            $encoded = '(' . $this->escapePdfAscii($text) . ')';
            $useFont = $font;
            $approxWidth = strlen($text) * ($size * ($font === 'F2' || $font === 'F3' ? 0.56 : 0.52));
        } else {
            // Check if string only has common Latin/punctuation chars that clean-convert to ASCII
            $asciiCandidate = str_replace(['¥', '—', '–', '•', 'é', 'É', 'â', 'Â', '’', '‘', '“', '”'], ['JPY ', '-', '-', '-', 'e', 'E', 'a', 'A', "'", "'", '"', '"'], $text);
            if (!$this->hasNonAscii($asciiCandidate)) {
                $encoded = '(' . $this->escapePdfAscii($asciiCandidate) . ')';
                $useFont = $font;
                $approxWidth = strlen($asciiCandidate) * ($size * ($font === 'F2' || $font === 'F3' ? 0.56 : 0.52));
            } else {
                $encoded = $this->encodeUtf16BeHex($text);
                $useFont = 'F4';
                $approxWidth = $this->estimateCjkWidth($text, $size);
            }
        }

        $drawX = $x;
        if ($align === 'right') {
            $drawX = max(36.0, $x - $approxWidth);
        } elseif ($align === 'center') {
            $drawX = max(36.0, $x - ($approxWidth / 2.0));
        }

        $this->commands[] = sprintf('BT /%s %.2F Tf 1 0 0 1 %s %s Tm %s Tj ET', $useFont, $size, $this->fmt($drawX), $this->fmt($y), $encoded);
    }

    private function formatYenPdf(int $amount, bool $isJa = false): string {
        if ($isJa) {
            return number_format($amount) . '円';
        }
        return 'JPY ' . number_format($amount);
    }

    private function truncateText(string $text, int $maxChars): string {
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            return mb_strlen($text, 'UTF-8') > $maxChars
                ? mb_substr($text, 0, $maxChars - 1, 'UTF-8') . '…'
                : $text;
        }
        return strlen($text) > $maxChars ? substr($text, 0, $maxChars - 3) . '...' : $text;
    }

    /**
     * Build complete PDF binary for a Sweet Choice order receipt in the active website language.
     */
    public function render(array $order, array $items, array $shopMeta): string {
        $this->commands = [];

        $isJa = function_exists('isJapanese') && isJapanese();
        $isPaid = (strtolower((string)($order['payment_status'] ?? 'pending')) === 'paid');
        $isCash = (strtolower((string)($order['payment_method'] ?? '')) === 'cash');
        $orderNumber = (string)($order['order_number'] ?? '');
        $orderDate = !empty($order['created_at']) ? date('Y/m/d H:i', strtotime($order['created_at'])) : date('Y/m/d H:i');
        $paidAtDisplay = !empty($order['paid_at']) ? date('Y/m/d H:i', strtotime($order['paid_at'])) : null;
        $confirmedByName = trim((string)($order['confirmed_by_name'] ?? ''));

        $fType = (string)($order['fulfillment_type'] ?? 'pickup');
        $fulfillmentLabel = function_exists('formatFulfillmentLabel')
            ? formatFulfillmentLabel($fType)
            : match ($fType) {
                'dine_in'  => $isJa ? '店内' : 'Dine-in',
                'delivery' => $isJa ? 'デリバリー' : 'Local Delivery',
                default    => $isJa ? '店頭受取' : 'Store Pickup',
            };
        if (!$isJa && $fType === 'dine_in') {
            $fulfillmentLabel = 'Dine-in (In-Store Cafe)';
        } elseif ($isJa && $fType === 'dine_in') {
            $fulfillmentLabel = '店内飲食（カフェ）';
        }

        $paymentMethodLabel = function_exists('formatPaymentMethodLabel')
            ? formatPaymentMethodLabel((string)($order['payment_method'] ?? ''), $order['payment_provider'] ?? null)
            : match ($order['payment_method'] ?? '') {
                'credit_card' => $isJa ? 'クレジットカード / デビットカード' : 'Credit / Debit Card',
                'online_pay'  => ($isJa ? 'オンライン決済' : 'Online Payment') . (!empty($order['payment_provider']) ? ' (' . $order['payment_provider'] . ')' : ''),
                'cash', 'cash_on_fulfillment' => $isJa ? '現金' : 'Cash',
                default => ucfirst(str_replace('_', ' ', (string)($order['payment_method'] ?? ''))),
            };

        $orderStatusLabel = self::formatOrderStatus((string)($order['status'] ?? 'Order Received'));
        $shopAddress = (string)($shopMeta['address'] ?? ($isJa ? '〒104-0061 東京都中央区銀座4丁目2-11' : 'Ginza 4-2-11, Chuo-ku, Tokyo 104-0061, Japan'));
        $shopPhone = (string)($shopMeta['phone'] ?? '+81 3-5555-0199');
        $shopHours = (string)($shopMeta['hours'] ?? ($isJa ? '月曜日～日曜日：10:00～20:00' : 'Mon - Sun: 10:00 AM - 8:00 PM'));

        // 1. Top Brand Header Band (Deep Espresso #382118)
        $this->setFillRgb(56, 33, 24);
        $this->drawRect(0, 0, $this->pageWidth, 108, 'f');

        // Dusty Rose bottom accent bar (#C47C85)
        $this->setFillRgb(196, 124, 133);
        $this->drawRect(0, 108, $this->pageWidth, 4, 'f');

        // Left Brand Title (keep brand logo name in English across both languages)
        $this->setFillRgb(250, 246, 240);
        $this->drawText('SC  |  SWEET CHOICE', 44, 48, 20, 'F3', 'left');
        $this->setFillRgb(231, 212, 195);
        if ($isJa) {
            $docHeadingJa = $isPaid
                ? __('official_receipt_heading', '公式領収書')
                : __('order_confirmation_heading', 'ご注文確認書') . '（' . __('payment_badge_unpaid', '未払い') . '）';
            $headerDocSubtitle = __('receipt_atelier_subtitle', '東京・銀座アトリエ') . ' － ' . $docHeadingJa;
            $this->drawText($headerDocSubtitle, 44, 68, 9.5, 'F2', 'left');
            $this->drawText($shopAddress . '　' . __('footer_tel_label', '電話番号：') . $shopPhone, 44, 85, 8.5, 'F1', 'left');
        } else {
            $headerDocSubtitle = $isPaid
                ? 'ATELIER GINZA TOKYO  -  OFFICIAL PAYMENT RECEIPT'
                : 'ATELIER GINZA TOKYO  -  ORDER CONFIRMATION (UNPAID)';
            $this->drawText($headerDocSubtitle, 44, 68, 9, 'F2', 'left');
            $this->drawText($shopAddress, 44, 84, 8.5, 'F1', 'left');
        }

        // Right Payment Status Badge Box in Header
        if ($isPaid) {
            $this->setFillRgb(235, 247, 231);
            $this->setStrokeRgb(95, 138, 82);
            $this->drawRect(404, 28, 148, 52, 'B', 1.2);
            $this->setFillRgb(38, 91, 29);
            if ($isJa) {
                $this->drawText(__('payment_badge_paid', 'お支払い済み'), 478, 49, 12.5, 'F2', 'center');
                $this->drawText(__('payment_completed_title', 'お支払いが完了しました'), 478, 67, 8, 'F2', 'center');
            } else {
                $this->drawText('PAID', 478, 50, 14, 'F2', 'center');
                $this->drawText('PAYMENT COMPLETED', 478, 67, 8, 'F2', 'center');
            }
        } else {
            $this->setFillRgb(255, 244, 224);
            $this->setStrokeRgb(184, 130, 53);
            $this->drawRect(402, 28, 150, 52, 'B', 1.2);
            $this->setFillRgb(138, 86, 22);
            if ($isJa) {
                $this->drawText(__('payment_badge_unpaid', '未払い'), 477, 49, 12.5, 'F2', 'center');
                $this->drawText(__('payment_badge_pending', 'お支払い待ち'), 477, 67, 8.5, 'F2', 'center');
            } else {
                $this->drawText('UNPAID', 477, 48, 13, 'F2', 'center');
                $this->drawText('PAYMENT PENDING', 477, 66, 8.5, 'F2', 'center');
            }
        }

        // 2. Document State Banner Box
        $y = 128.0;
        if ($isPaid) {
            $this->setFillRgb(240, 249, 238);
            $this->setStrokeRgb(166, 209, 157);
            $this->drawRect(44, $y, 508, 62, 'B', 0.9);
            $this->setFillRgb(38, 91, 29);
            if ($isJa) {
                $this->drawText(__('official_receipt_heading', '公式領収書') . ' － ' . __('payment_completed_title', 'お支払いが完了しました'), 58, $y + 19, 10, 'F2', 'left');
                $this->setFillRgb(55, 92, 50);
                $this->drawText(__('cash_payment_completed_msg', 'ありがとうございます。お支払いが正常に確認・記録されました。'), 58, $y + 35, 8.5, 'F1', 'left');
                $confLine = __('payment_confirmed_at_label', 'お支払い確認日時') . '：' . ($paidAtDisplay ?: $orderDate)
                    . ' ｜ ' . __('payment_section', 'お支払い方法') . '：' . $paymentMethodLabel;
                if ($confirmedByName !== '') {
                    $confLine .= ' ｜ ' . __('payment_confirmed_by_label', '確認スタッフ') . '：' . $confirmedByName;
                }
                $this->drawText($this->truncateText($confLine, 78), 58, $y + 51, 7.8, 'F1', 'left');
            } else {
                $this->drawText('OFFICIAL PAYMENT RECEIPT  -  PAYMENT COMPLETED (PAID)', 58, $y + 19, 10, 'F2', 'left');
                $this->setFillRgb(55, 92, 50);
                $this->drawText(__('cash_payment_completed_msg', 'Thank you! Your payment has been confirmed and recorded.'), 58, $y + 35, 8.5, 'F1', 'left');
                $confLine = 'Confirmed Date & Time: ' . ($paidAtDisplay ?: $orderDate) . '   |   Method: ' . $paymentMethodLabel;
                if ($confirmedByName !== '') {
                    $confLine .= '   |   Staff: ' . $confirmedByName;
                }
                $this->drawText($confLine, 58, $y + 51, 8.5, 'F1', 'left');
            }
            $y += 76;
        } else {
            $this->setFillRgb(255, 248, 237);
            $this->setStrokeRgb(219, 175, 110);
            $this->drawRect(44, $y, 508, 66, 'B', 0.9);
            $this->setFillRgb(138, 86, 22);
            if ($isJa) {
                $this->drawText(__('order_confirmation_heading', 'ご注文確認書') . ' － ' . __('payment_pending_banner_title', 'お支払い待ち – 店頭レジにてお支払いください'), 58, $y + 19, 9.5, 'F2', 'left');
                $this->setFillRgb(95, 67, 36);
                $this->drawText('ご注文を受け付けました。ご来店時に店内レジにて ' . $this->formatYenPdf((int)$order['grand_total'], true) . ' を現金でお支払いください。', 58, $y + 37, 8.5, 'F1', 'left');
                $this->drawText('状況：未払い・お支払い待ち（公式領収書はスタッフのお支払い確認後に発行されます）', 58, $y + 53, 8.2, 'F2', 'left');
            } else {
                $this->drawText('ORDER CONFIRMATION  -  PAYMENT PENDING - PLEASE PAY AT COUNTER', 58, $y + 19, 9.8, 'F2', 'left');
                $this->setFillRgb(95, 67, 36);
                $this->drawText('Your order has been received successfully. Please pay ' . $this->formatYenPdf((int)$order['grand_total'], false) . ' at the counter when you visit our cafe.', 58, $y + 37, 8.7, 'F1', 'left');
                $this->drawText('STATUS: UNPAID / PAYMENT PENDING. Not an official paid receipt (issued only after staff confirms payment).', 58, $y + 53, 8.2, 'F2', 'left');
            }
            $y += 80;
        }

        // 3. Order & Customer Info Two-Column Card
        $hasDeliveryAddr = ($fType === 'delivery' && !empty($order['address']));
        $infoBoxH = $hasDeliveryAddr ? 132.0 : 118.0;
        $this->setFillRgb(250, 246, 240);
        $this->setStrokeRgb(235, 220, 210);
        $this->drawRect(44, $y, 508, $infoBoxH, 'B', 0.8);

        // Left Column: Order Info
        $this->setFillRgb(155, 81, 92);
        $this->drawText(__('receipt_order_info_heading', 'ORDER INFORMATION'), 58, $y + 18, 8.5, 'F2', 'left');
        $this->setFillRgb(61, 38, 29);
        if ($isJa) {
            $this->drawText(__('order_number', '注文番号') . '：' . $orderNumber, 58, $y + 36, 9, 'F2', 'left');
            $this->drawText(__('order_date_label', 'ご注文日時') . '：' . $orderDate, 58, $y + 52, 8.8, 'F1', 'left');
            $this->drawText(__('fulfillment_type', '受取・配送方法') . '：' . $fulfillmentLabel, 58, $y + 68, 8.8, 'F1', 'left');
            $this->drawText(__('order_status', 'ご注文状況') . '：' . $orderStatusLabel, 58, $y + 84, 8.8, 'F1', 'left');
            if ($fType === 'pickup' && !empty($order['pickup_date'])) {
                $this->drawText(__('receipt_pickup_slot_label', '受取予定日時') . '：' . $order['pickup_date'] . ' (' . ($order['pickup_time'] ?? '') . ')', 58, $y + 100, 8.5, 'F1', 'left');
            } elseif ($fType === 'delivery' && !empty($order['delivery_date'])) {
                $this->drawText(__('receipt_delivery_slot_label', '配達予定日時') . '：' . $order['delivery_date'] . ' (' . ($order['delivery_time'] ?? '') . ')', 58, $y + 100, 8.5, 'F1', 'left');
                if ($hasDeliveryAddr) {
                    $delivAddr = trim((string)($order['address'] ?? '') . ' ' . (string)($order['apartment'] ?? ''));
                    if (!empty($order['postal_code'])) {
                        $delivAddr = '〒' . $order['postal_code'] . ' ' . $delivAddr;
                    }
                    $this->drawText('お届け先：' . $this->truncateText($delivAddr, 24), 58, $y + 116, 8.2, 'F1', 'left');
                }
            } else {
                $this->drawText(__('receipt_cafe_location_label', '店舗住所') . '：' . $this->truncateText($shopAddress, 30), 58, $y + 100, 8.0, 'F1', 'left');
            }
        } else {
            $this->drawText('Order Number:   ' . $orderNumber, 58, $y + 36, 9.5, 'F2', 'left');
            $this->drawText('Order Date:     ' . $orderDate, 58, $y + 52, 9, 'F1', 'left');
            $this->drawText('Fulfillment:    ' . $fulfillmentLabel, 58, $y + 68, 9, 'F1', 'left');
            $this->drawText('Order Status:   ' . $orderStatusLabel, 58, $y + 84, 9, 'F1', 'left');
            if ($fType === 'pickup' && !empty($order['pickup_date'])) {
                $this->drawText('Pickup Slot:    ' . $order['pickup_date'] . ' (' . ($order['pickup_time'] ?? '') . ')', 58, $y + 100, 9, 'F1', 'left');
            } elseif ($fType === 'delivery' && !empty($order['delivery_date'])) {
                $this->drawText('Delivery Slot:  ' . $order['delivery_date'] . ' (' . ($order['delivery_time'] ?? '') . ')', 58, $y + 100, 9, 'F1', 'left');
                if ($hasDeliveryAddr) {
                    $delivAddr = trim((string)($order['address'] ?? '') . ' ' . (string)($order['apartment'] ?? ''));
                    if (!empty($order['postal_code'])) {
                        $delivAddr .= ' (' . $order['postal_code'] . ')';
                    }
                    $this->drawText('Address:        ' . $this->truncateText($delivAddr, 32), 58, $y + 116, 8.5, 'F1', 'left');
                }
            } else {
                $this->drawText('Cafe Location:  ' . $this->truncateText($shopAddress, 34), 58, $y + 100, 9, 'F1', 'left');
            }
        }

        // Right Column: Payment Details (no personal customer information)
        $this->setFillRgb(155, 81, 92);
        $this->drawText(__('receipt_payment_details_heading', 'PAYMENT DETAILS'), 310, $y + 18, 8.5, 'F2', 'left');
        $this->setFillRgb(61, 38, 29);
        if ($isJa) {
            $this->drawText(__('payment_section', 'お支払い方法') . '：' . $this->truncateText($paymentMethodLabel, 24), 310, $y + 36, 8.6, 'F1', 'left');
            if ($isPaid) {
                $this->setFillRgb(38, 91, 29);
                $this->drawText(__('payment_status_label', 'お支払い状況') . '：' . __('payment_badge_paid', 'お支払い済み'), 310, $y + 52, 8.6, 'F2', 'left');
                $this->setFillRgb(61, 38, 29);
                $this->drawText(__('payment_confirmed_at_label', 'お支払い確認日時') . '：' . ($paidAtDisplay ?: $orderDate), 310, $y + 68, 8.5, 'F1', 'left');
                if ($confirmedByName !== '') {
                    $this->drawText(__('payment_confirmed_by_label', '確認スタッフ') . '：' . $this->truncateText($confirmedByName, 20), 310, $y + 84, 8.5, 'F1', 'left');
                }
            } else {
                $this->setFillRgb(138, 86, 22);
                $cashSuffix = $isCash ? '（' . __('receipt_pay_cash_counter_note', '店頭現金払い') . '）' : '';
                $this->drawText(__('payment_status_label', 'お支払い状況') . '：' . __('payment_badge_pending', 'お支払い待ち') . $cashSuffix, 310, $y + 52, 8.5, 'F2', 'left');
            }
        } else {
            $this->drawText('Method:   ' . $paymentMethodLabel, 310, $y + 36, 9, 'F1', 'left');
            if ($isPaid) {
                $this->setFillRgb(38, 91, 29);
                $this->drawText('Status:   PAID', 310, $y + 52, 9, 'F2', 'left');
                $this->setFillRgb(61, 38, 29);
                $this->drawText('Paid At:  ' . ($paidAtDisplay ?: $orderDate), 310, $y + 68, 9, 'F1', 'left');
                if ($confirmedByName !== '') {
                    $this->drawText('Staff:    ' . $this->truncateText($confirmedByName, 26), 310, $y + 84, 9, 'F1', 'left');
                }
            } else {
                $this->setFillRgb(138, 86, 22);
                $this->drawText('Status:   PENDING' . ($isCash ? ' (Pay Cash at Counter)' : ''), 310, $y + 52, 9, 'F2', 'left');
            }
        }

        // 4. Itemized Order Table
        $y += $infoBoxH + 18;
        $this->setFillRgb(56, 33, 24);
        $this->drawRect(44, $y, 508, 24, 'f');
        $this->setFillRgb(250, 246, 240);
        if ($isJa) {
            $this->drawText('商品名', 54, $y + 15.5, 8.5, 'F2', 'left');
            $this->drawText(__('quantity', '数量'), 345, $y + 15.5, 8.5, 'F2', 'center');
            $this->drawText(__('receipt_unit_price', '単価'), 442, $y + 15.5, 8.5, 'F2', 'right');
            $this->drawText(__('subtotal', '小計'), 542, $y + 15.5, 8.5, 'F2', 'right');
        } else {
            $this->drawText('ITEM', 54, $y + 15.5, 8.5, 'F2', 'left');
            $this->drawText('QTY', 345, $y + 15.5, 8.5, 'F2', 'center');
            $this->drawText('UNIT PRICE', 442, $y + 15.5, 8.5, 'F2', 'right');
            $this->drawText('TOTAL', 542, $y + 15.5, 8.5, 'F2', 'right');
        }

        $y += 24;
        $maxItemsY = 615.0;
        foreach ($items as $idx => $item) {
            if ($y > $maxItemsY) {
                $this->setFillRgb(112, 83, 70);
                $moreText = sprintf(__('receipt_additional_items', '... additional items included in order #%s'), $orderNumber);
                $this->drawText($moreText, 54, $y + 14, 8.5, 'F1', 'left');
                $y += 22;
                break;
            }
            $rowHeight = !empty($item['customization_summary']) || (!empty($item['discount_amount']) && (int)$item['discount_amount'] > 0) ? 34.0 : 24.0;
            if ($idx % 2 === 1) {
                $this->setFillRgb(252, 249, 246);
                $this->drawRect(44, $y, 508, $rowHeight, 'f');
            }

            $itemName = function_exists('getLocalized')
                ? (getLocalized($item, 'prod_name') ?: (string)($item['product_name'] ?? ''))
                : ($isJa
                    ? (string)(!empty($item['prod_name_ja']) ? $item['prod_name_ja'] : ($item['product_name'] ?? ''))
                    : (string)(!empty($item['prod_name_en']) ? $item['prod_name_en'] : ($item['product_name'] ?? '')));
            $qty = (int)($item['quantity'] ?? 1);
            $unitPrice = (int)($item['price'] ?? 0) + (int)($item['customization_price'] ?? 0);
            $lineSub = (int)($item['subtotal'] ?? ($unitPrice * $qty));

            $this->setFillRgb(61, 38, 29);
            $this->drawText($this->truncateText($itemName, $isJa ? 26 : 44), 54, $y + 15, 9.5, 'F2', 'left');
            $this->drawText((string)$qty, 345, $y + 15, 9.5, 'F1', 'center');
            $this->drawText($this->formatYenPdf($unitPrice, $isJa), 442, $y + 15, 9, 'F1', 'right');
            $this->drawText($this->formatYenPdf($lineSub, $isJa), 542, $y + 15, 9.5, 'F2', 'right');

            $subParts = [];
            if (!empty($item['discount_amount']) && (int)$item['discount_amount'] > 0) {
                $subParts[] = ($isJa ? __('pairing_discount_applied', 'セット割引適用中') . ' -' : 'Bundle Discount -')
                    . $this->formatYenPdf((int)$item['discount_amount'], $isJa);
            }
            if (!empty($item['customization_summary'])) {
                $subParts[] = $this->truncateText((string)$item['customization_summary'], $isJa ? 34 : 58);
            }
            if (!empty($subParts)) {
                $this->setFillRgb(112, 83, 70);
                $this->drawText(implode($isJa ? ' ／ ' : ' | ', $subParts), 54, $y + 27, 7.8, 'F1', 'left');
            }

            $this->setStrokeRgb(235, 220, 210);
            $this->drawLine(44, $y + $rowHeight, 552, $y + $rowHeight, 0.5);
            $y += $rowHeight;
        }

        // 5. Totals Breakdown (Right-Aligned Box)
        $y += 16;
        $pairingDisc = (int)($order['pairing_discount_total'] ?? 0);
        $gameDisc = (int)($order['game_discount_total'] ?? 0);
        $eligibleSubtotal = (int)($order['subtotal'] ?? 0) + $pairingDisc;
        $customTotal = (int)($order['customization_total'] ?? 0);
        $deliveryFee = (int)($order['delivery_fee'] ?? 0);
        $serviceFee = (int)($order['service_fee'] ?? 0);
        $grandTotal = (int)($order['grand_total'] ?? 0);

        $summaryLines = [
            [$isJa ? __('product_subtotal', '商品小計') : 'Product Subtotal', $this->formatYenPdf($eligibleSubtotal, $isJa), false],
        ];
        if ($customTotal > 0) {
            $summaryLines[] = [$isJa ? __('customization_fees', 'オプション追加料金') : 'Customization Fees', $this->formatYenPdf($customTotal, $isJa), false];
        }
        if ($pairingDisc > 0) {
            $summaryLines[] = [$isJa ? __('pairing_cart_discount_label', 'ペアリングセット割引') : 'Pairing Bundle Discount', '-' . $this->formatYenPdf($pairingDisc, $isJa), true];
        }
        if ($gameDisc > 0) {
            $summaryLines[] = [$isJa ? __('checkout_minigame_discount', 'ミニゲーム割引') : 'Mini-Game Discount', '-' . $this->formatYenPdf($gameDisc, $isJa), true];
        }
        if ($deliveryFee > 0) {
            $summaryLines[] = [$isJa ? __('delivery_fee', '配送料') : 'Delivery Fee', $this->formatYenPdf($deliveryFee, $isJa), false];
        }
        if ($serviceFee > 0) {
            $summaryLines[] = [$isJa ? __('service_fee', 'サービス料') : 'Service Fee', $this->formatYenPdf($serviceFee, $isJa), false];
        }

        $boxH = (count($summaryLines) * 18) + 42;
        $this->setFillRgb(250, 246, 240);
        $this->setStrokeRgb(235, 220, 210);
        $this->drawRect(310, $y, 242, $boxH, 'B', 0.8);

        $sy = $y + 18;
        $colon = $isJa ? '：' : ':';
        foreach ($summaryLines as [$label, $val, $isDiscount]) {
            if ($isDiscount) {
                $this->setFillRgb(46, 125, 50);
            } else {
                $this->setFillRgb(85, 62, 52);
            }
            $this->drawText($label . $colon, 324, $sy, 9, 'F1', 'left');
            $this->drawText($val, 538, $sy, 9, $isDiscount ? 'F2' : 'F1', 'right');
            $sy += 18;
        }

        $this->setStrokeRgb(196, 124, 133);
        $this->drawLine(322, $sy - 6, 540, $sy - 6, 0.9);
        $this->setFillRgb(56, 33, 24);
        if ($isJa) {
            $totalLabel = ($isPaid ? __('receipt_total_paid_label', 'お支払い合計') : __('payment_amount_due_label', 'お支払い予定金額')) . '：';
        } else {
            $totalLabel = $isPaid ? 'TOTAL PAID:' : 'TOTAL DUE:';
        }
        $this->drawText($totalLabel, 324, $sy + 12, 10.5, 'F2', 'left');
        $this->drawText($this->formatYenPdf($grandTotal, $isJa), 538, $sy + 12, 11.5, 'F2', 'right');

        // 6. Footer Brand Signature
        $footerY = 782.0;
        $this->setStrokeRgb(235, 220, 210);
        $this->drawLine(44, $footerY, 552, $footerY, 0.7);
        $this->setFillRgb(112, 83, 70);
        if ($isJa) {
            $footerLine1 = __('receipt_store_footer_name', 'スウィートチョイス 銀座本店カフェ')
                . ' ｜ ' . __('footer_tel_label', '電話番号：') . $shopPhone
                . ' ｜ ' . $shopHours;
            $footerLine2 = $isPaid
                ? __('receipt_paid_footer_note', 'ご利用ありがとうございます。表示価格はすべて日本円（消費税込）です。')
                : __('receipt_unpaid_footer_note', '※ 未払いのご注文確認書です（公式領収書はお支払い確認後に発行されます）');
        } else {
            $footerLine1 = 'Sweet Choice Ginza Boutique Cafe  |  Tel: ' . $shopPhone . '  |  ' . $shopHours;
            $footerLine2 = $isPaid
                ? 'Thank you for your order! Official Payment Receipt  -  All prices in Japanese Yen (JPY) including tax.'
                : 'Order Confirmation (UNPAID / PAYMENT PENDING)  -  Please pay at counter. Official receipt issued after payment.';
        }
        $this->drawText($footerLine1, 297.64, $footerY + 16, 8, 'F1', 'center');
        $this->drawText($footerLine2, 297.64, $footerY + 29, 7.5, 'F1', 'center');

        return $this->assemblePdf();
    }

    private function assemblePdf(): string {
        $stream = implode("\n", $this->commands) . "\n";
        $objects = [];

        // 1: Catalog
        $objects[1] = "<< /Type /Catalog /Pages 2 0 R >>";
        // 2: Pages
        $objects[2] = "<< /Type /Pages /Kids [3 0 R] /Count 1 >>";
        // 3: Page (A4)
        $objects[3] = sprintf(
            "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 4 0 R /F2 5 0 R /F3 6 0 R /F4 7 0 R >> >> /Contents 9 0 R >>",
            $this->pageWidth,
            $this->pageHeight
        );
        // 4: Helvetica Regular
        $objects[4] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>";
        // 5: Helvetica Bold
        $objects[5] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>";
        // 6: Times Bold (Luxury Serif Brand Title)
        $objects[6] = "<< /Type /Font /Subtype /Type1 /BaseFont /Times-Bold /Encoding /WinAnsiEncoding >>";
        // 7: Type0 Japanese CJK Font (standard Adobe-Japan1 built-in)
        $objects[7] = "<< /Type /Font /Subtype /Type0 /BaseFont /HeiseiKakuGo-W5 /Encoding /UniJIS-UCS2-H /DescendantFonts [8 0 R] >>";
        // 8: CIDFont Descendant for Japanese text (half-width ASCII & half-width Katakana metrics + full-width CJK default)
        $objects[8] = "<< /Type /Font /Subtype /CIDFontType0 /BaseFont /HeiseiKakuGo-W5 /CIDSystemInfo << /Registry (Adobe) /Ordering (Japan1) /Supplement 2 >> /DW 1000 /W [1 95 500 325 389 500] >>";
        // 9: Content Stream
        $objects[9] = "<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "endstream";

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0 => 0];
        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($pdf);
            $pdf .= "{$num} 0 obj\n{$body}\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $count = count($objects) + 1;
        $pdf .= "xref\n0 {$count}\n0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

        return $pdf;
    }
}
