<?php
/**
 * Sweet Choice - Zero-Dependency Pure-PHP Bakery Receipt PDF Generator (PDF 1.4)
 * Produces a clean, Sweet Choice Ginza branded A4 PDF receipt reflecting live database payment status:
 * - Before cash confirmation: clearly displays PAYMENT PENDING & amount due at counter (never PAID).
 * - After confirmation: clearly displays PAID, PAYMENT COMPLETED, and actual payment date/time.
 * Supports both Latin (Helvetica / Times-Bold) and Japanese UTF-16BE text (HeiseiKakuGo-W5 / UniJIS-UCS2-H).
 */

class SweetChoiceReceiptPDF {
    private array $commands = [];
    private float $pageWidth = 595.28;
    private float $pageHeight = 841.89;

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

    /**
     * Draw single-line text at (x, yTop) where yTop is baseline distance from top of page.
     * Supports left or right alignment. Automatically uses CJK font F4 when Japanese characters appear.
     */
    private function drawText(string $text, float $x, float $yTop, float $size = 10.0, string $font = 'F1', string $align = 'left'): void {
        $text = trim(str_replace(["\r", "\n"], ' ', $text));
        if ($text === '') {
            return;
        }
        $y = $this->pageHeight - $yTop;
        $isCjk = $this->hasNonAscii($text);

        // Normalize currency yen symbol for clean display across all PDF viewers
        if (!$isCjk) {
            $encoded = '(' . $this->escapePdfAscii($text) . ')';
            $useFont = $font;
            $approxWidth = strlen($text) * ($size * ($font === 'F2' || $font === 'F3' ? 0.56 : 0.52));
        } else {
            // Check if string only has common Latin/yen chars that clean-convert to ASCII
            $asciiCandidate = str_replace(['¥', '—', '–', '•', 'é', 'É', 'â', 'Â', '’', '‘', '“', '”'], ['JPY ', '-', '-', '-', 'e', 'E', 'a', 'A', "'", "'", '"', '"'], $text);
            if (!$this->hasNonAscii($asciiCandidate)) {
                $encoded = '(' . $this->escapePdfAscii($asciiCandidate) . ')';
                $useFont = $font;
                $approxWidth = strlen($asciiCandidate) * ($size * ($font === 'F2' || $font === 'F3' ? 0.56 : 0.52));
            } else {
                $encoded = $this->encodeUtf16BeHex($text);
                $useFont = 'F4';
                $charLen = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
                $approxWidth = $charLen * ($size * 0.85);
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

    private function formatYenPdf(int $amount): string {
        return 'JPY ' . number_format($amount);
    }

    private function truncateText(string $text, int $maxChars): string {
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            return mb_strlen($text, 'UTF-8') > $maxChars
                ? mb_substr($text, 0, $maxChars - 3, 'UTF-8') . '...'
                : $text;
        }
        return strlen($text) > $maxChars ? substr($text, 0, $maxChars - 3) . '...' : $text;
    }

    /**
     * Build complete PDF binary for a Sweet Choice order receipt.
     */
    public function render(array $order, array $items, array $shopMeta): string {
        $this->commands = [];

        $isPaid = (strtolower((string)($order['payment_status'] ?? 'pending')) === 'paid');
        $isCash = (strtolower((string)($order['payment_method'] ?? '')) === 'cash');
        $orderNumber = (string)($order['order_number'] ?? '');
        $orderDate = !empty($order['created_at']) ? date('Y/m/d H:i', strtotime($order['created_at'])) : date('Y/m/d H:i');
        $paidAtDisplay = !empty($order['paid_at']) ? date('Y/m/d H:i', strtotime($order['paid_at'])) : null;
        $confirmedByName = trim((string)($order['confirmed_by_name'] ?? ''));

        $fulfillmentLabel = match ($order['fulfillment_type'] ?? '') {
            'dine_in' => 'Dine-in (In-Store Cafe)',
            'delivery' => 'Local Delivery',
            default => 'Store Pickup',
        };

        $paymentMethodLabel = match ($order['payment_method'] ?? '') {
            'credit_card' => 'Credit / Debit Card',
            'online_pay' => 'Online Payment' . (!empty($order['payment_provider']) ? ' (' . $order['payment_provider'] . ')' : ''),
            'cash', 'cash_on_fulfillment' => 'Cash',
            default => ucfirst(str_replace('_', ' ', (string)($order['payment_method'] ?? ''))),
        };

        // 1. Top Brand Header Band (Deep Espresso #382118)
        $this->setFillRgb(56, 33, 24);
        $this->drawRect(0, 0, $this->pageWidth, 108, 'f');

        // Dusty Rose bottom accent bar (#C47C85)
        $this->setFillRgb(196, 124, 133);
        $this->drawRect(0, 108, $this->pageWidth, 4, 'f');

        // Left Brand Title (strictly separates ORDER CONFIRMATION vs OFFICIAL PAYMENT RECEIPT)
        $this->setFillRgb(250, 246, 240);
        $this->drawText('SC  |  SWEET CHOICE', 44, 48, 20, 'F3', 'left');
        $this->setFillRgb(231, 212, 195);
        $headerDocSubtitle = $isPaid
            ? 'ATELIER GINZA TOKYO  -  OFFICIAL PAYMENT RECEIPT'
            : 'ATELIER GINZA TOKYO  -  ORDER CONFIRMATION (UNPAID)';
        $this->drawText($headerDocSubtitle, 44, 68, 9, 'F2', 'left');
        $this->drawText($shopMeta['address'] ?? 'Ginza 4-2-11, Chuo-ku, Tokyo 104-0061, Japan', 44, 84, 8.5, 'F1', 'left');

        // Right Payment Status Badge Box in Header
        if ($isPaid) {
            $this->setFillRgb(235, 247, 231);
            $this->setStrokeRgb(95, 138, 82);
            $this->drawRect(408, 28, 144, 52, 'B', 1.2);
            $this->setFillRgb(38, 91, 29);
            $this->drawText('PAID', 480, 50, 14, 'F2', 'center');
            $this->drawText('PAYMENT COMPLETED', 480, 67, 8, 'F2', 'center');
        } else {
            $this->setFillRgb(255, 244, 224);
            $this->setStrokeRgb(184, 130, 53);
            $this->drawRect(402, 28, 150, 52, 'B', 1.2);
            $this->setFillRgb(138, 86, 22);
            $this->drawText('UNPAID', 477, 48, 13, 'F2', 'center');
            $this->drawText('PAYMENT PENDING', 477, 66, 8.5, 'F2', 'center');
        }

        // 2. Document State Banner Box
        $y = 130.0;
        if ($isPaid) {
            $this->setFillRgb(240, 249, 238);
            $this->setStrokeRgb(166, 209, 157);
            $this->drawRect(44, $y, 508, 52, 'B', 0.9);
            $this->setFillRgb(38, 91, 29);
            $this->drawText('OFFICIAL PAYMENT RECEIPT  -  PAYMENT COMPLETED (PAID)', 58, $y + 20, 10, 'F2', 'left');
            $confLine = 'Confirmed Date & Time: ' . ($paidAtDisplay ?: $orderDate) . '   |   Method: ' . $paymentMethodLabel;
            if ($confirmedByName !== '') {
                $confLine .= '   |   Staff: ' . $confirmedByName;
            }
            $this->setFillRgb(55, 92, 50);
            $this->drawText($confLine, 58, $y + 38, 8.5, 'F1', 'left');
        } else {
            $this->setFillRgb(255, 248, 237);
            $this->setStrokeRgb(219, 175, 110);
            $this->drawRect(44, $y, 508, 66, 'B', 0.9);
            $this->setFillRgb(138, 86, 22);
            $this->drawText('ORDER CONFIRMATION  -  PAYMENT PENDING - PLEASE PAY AT COUNTER', 58, $y + 19, 9.8, 'F2', 'left');
            $this->setFillRgb(95, 67, 36);
            $this->drawText('Your order has been received successfully. Please pay ' . $this->formatYenPdf((int)$order['grand_total']) . ' at the counter when you visit our cafe.', 58, $y + 37, 8.7, 'F1', 'left');
            $this->drawText('STATUS: UNPAID / PAYMENT PENDING. Not an official paid receipt (issued only after staff confirms payment).', 58, $y + 53, 8.2, 'F2', 'left');
        }

        // 3. Order & Customer Info Two-Column Card
        $y += ($isPaid ? 68 : 82);
        $this->setFillRgb(250, 246, 240);
        $this->setStrokeRgb(235, 220, 210);
        $this->drawRect(44, $y, 508, 118, 'B', 0.8);

        // Left Column: Order Info
        $this->setFillRgb(155, 81, 92);
        $this->drawText('ORDER INFORMATION', 58, $y + 18, 8.5, 'F2', 'left');
        $this->setFillRgb(61, 38, 29);
        $this->drawText('Order Number:   ' . $orderNumber, 58, $y + 36, 9.5, 'F2', 'left');
        $this->drawText('Order Date:     ' . $orderDate, 58, $y + 52, 9, 'F1', 'left');
        $this->drawText('Fulfillment:    ' . $fulfillmentLabel, 58, $y + 68, 9, 'F1', 'left');
        $this->drawText('Order Status:   ' . (string)($order['status'] ?? 'Order Received'), 58, $y + 84, 9, 'F1', 'left');
        if (($order['fulfillment_type'] ?? '') === 'pickup' && !empty($order['pickup_date'])) {
            $this->drawText('Pickup Slot:    ' . $order['pickup_date'] . ' (' . ($order['pickup_time'] ?? '') . ')', 58, $y + 100, 9, 'F1', 'left');
        } elseif (($order['fulfillment_type'] ?? '') === 'delivery' && !empty($order['delivery_date'])) {
            $this->drawText('Delivery Slot:  ' . $order['delivery_date'] . ' (' . ($order['delivery_time'] ?? '') . ')', 58, $y + 100, 9, 'F1', 'left');
        } else {
            $this->drawText('Cafe Location:  Ginza 4-2-11, Chuo-ku, Tokyo', 58, $y + 100, 9, 'F1', 'left');
        }

        // Right Column: Customer & Payment Info
        $this->setFillRgb(155, 81, 92);
        $this->drawText('CUSTOMER & PAYMENT DETAILS', 310, $y + 18, 8.5, 'F2', 'left');
        $this->setFillRgb(61, 38, 29);
        $this->drawText('Customer:  ' . $this->truncateText((string)($order['customer_name'] ?? ''), 32), 310, $y + 36, 9.5, 'F2', 'left');
        $this->drawText('Phone:     ' . (string)($order['customer_phone'] ?? ''), 310, $y + 52, 9, 'F1', 'left');
        $this->drawText('Email:     ' . $this->truncateText((string)($order['customer_email'] ?? ''), 34), 310, $y + 68, 9, 'F1', 'left');
        $this->drawText('Method:    ' . $paymentMethodLabel, 310, $y + 84, 9, 'F1', 'left');
        if ($isPaid) {
            $this->setFillRgb(38, 91, 29);
            $this->drawText('Payment:   PAID (' . ($paidAtDisplay ?: $orderDate) . ')', 310, $y + 100, 9, 'F2', 'left');
        } else {
            $this->setFillRgb(138, 86, 22);
            $this->drawText('Payment:   PENDING' . ($isCash ? ' (Pay Cash at Counter)' : ''), 310, $y + 100, 9, 'F2', 'left');
        }

        // 4. Itemized Order Table
        $y += 138;
        $this->setFillRgb(56, 33, 24);
        $this->drawRect(44, $y, 508, 24, 'f');
        $this->setFillRgb(250, 246, 240);
        $this->drawText('ITEM', 54, $y + 15.5, 8.5, 'F2', 'left');
        $this->drawText('QTY', 345, $y + 15.5, 8.5, 'F2', 'center');
        $this->drawText('UNIT PRICE', 442, $y + 15.5, 8.5, 'F2', 'right');
        $this->drawText('TOTAL', 542, $y + 15.5, 8.5, 'F2', 'right');

        $y += 24;
        $maxItemsY = 620.0;
        foreach ($items as $idx => $item) {
            if ($y > $maxItemsY) {
                $this->setFillRgb(112, 83, 70);
                $this->drawText('... additional items included in order #' . $orderNumber, 54, $y + 14, 8.5, 'F1', 'left');
                $y += 22;
                break;
            }
            $rowHeight = !empty($item['customization_summary']) || (!empty($item['discount_amount']) && (int)$item['discount_amount'] > 0) ? 34.0 : 24.0;
            if ($idx % 2 === 1) {
                $this->setFillRgb(252, 249, 246);
                $this->drawRect(44, $y, 508, $rowHeight, 'f');
            }

            $itemName = (string)($item['prod_name_en'] ?: $item['product_name']);
            $qty = (int)($item['quantity'] ?? 1);
            $unitPrice = (int)($item['price'] ?? 0) + (int)($item['customization_price'] ?? 0);
            $lineSub = (int)($item['subtotal'] ?? ($unitPrice * $qty));

            $this->setFillRgb(61, 38, 29);
            $this->drawText($this->truncateText($itemName, 44), 54, $y + 15, 9.5, 'F2', 'left');
            $this->drawText((string)$qty, 345, $y + 15, 9.5, 'F1', 'center');
            $this->drawText($this->formatYenPdf($unitPrice), 442, $y + 15, 9, 'F1', 'right');
            $this->drawText($this->formatYenPdf($lineSub), 542, $y + 15, 9.5, 'F2', 'right');

            $subParts = [];
            if (!empty($item['discount_amount']) && (int)$item['discount_amount'] > 0) {
                $subParts[] = 'Bundle Discount -' . $this->formatYenPdf((int)$item['discount_amount']);
            }
            if (!empty($item['customization_summary'])) {
                $subParts[] = $this->truncateText((string)$item['customization_summary'], 58);
            }
            if (!empty($subParts)) {
                $this->setFillRgb(112, 83, 70);
                $this->drawText(implode(' | ', $subParts), 54, $y + 27, 7.8, 'F1', 'left');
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
            ['Product Subtotal', $this->formatYenPdf($eligibleSubtotal), false],
        ];
        if ($customTotal > 0) {
            $summaryLines[] = ['Customization Fees', $this->formatYenPdf($customTotal), false];
        }
        if ($pairingDisc > 0) {
            $summaryLines[] = ['Pairing Bundle Discount', '-' . $this->formatYenPdf($pairingDisc), true];
        }
        if ($gameDisc > 0) {
            $summaryLines[] = ['Mini-Game Discount', '-' . $this->formatYenPdf($gameDisc), true];
        }
        if ($deliveryFee > 0) {
            $summaryLines[] = ['Delivery Fee', $this->formatYenPdf($deliveryFee), false];
        }
        if ($serviceFee > 0) {
            $summaryLines[] = ['Service Fee', $this->formatYenPdf($serviceFee), false];
        }

        $boxH = (count($summaryLines) * 18) + 42;
        $this->setFillRgb(250, 246, 240);
        $this->setStrokeRgb(235, 220, 210);
        $this->drawRect(310, $y, 242, $boxH, 'B', 0.8);

        $sy = $y + 18;
        foreach ($summaryLines as [$label, $val, $isDiscount]) {
            if ($isDiscount) {
                $this->setFillRgb(46, 125, 50);
            } else {
                $this->setFillRgb(85, 62, 52);
            }
            $this->drawText($label . ':', 324, $sy, 9, 'F1', 'left');
            $this->drawText($val, 538, $sy, 9, $isDiscount ? 'F2' : 'F1', 'right');
            $sy += 18;
        }

        $this->setStrokeRgb(196, 124, 133);
        $this->drawLine(322, $sy - 6, 540, $sy - 6, 0.9);
        $this->setFillRgb(56, 33, 24);
        $totalLabel = $isPaid ? 'TOTAL PAID:' : 'TOTAL DUE:';
        $this->drawText($totalLabel, 324, $sy + 12, 11, 'F2', 'left');
        $this->drawText($this->formatYenPdf($grandTotal), 538, $sy + 12, 12, 'F2', 'right');

        // 6. Footer Brand Signature
        $footerY = 782.0;
        $this->setStrokeRgb(235, 220, 210);
        $this->drawLine(44, $footerY, 552, $footerY, 0.7);
        $this->setFillRgb(112, 83, 70);
        $this->drawText('Sweet Choice Ginza Boutique Cafe  |  Tel: ' . ($shopMeta['phone'] ?? '+81 3-5555-0199') . '  |  ' . ($shopMeta['hours'] ?? '10:00 AM - 8:00 PM'), 297.64, $footerY + 16, 8, 'F1', 'center');
        $footerLine2 = $isPaid
            ? 'Official Payment Receipt  -  All prices in Japanese Yen (JPY) including consumption tax.'
            : 'Order Confirmation (UNPAID / PAYMENT PENDING)  -  Please pay at counter. Official receipt issued after payment.';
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
        // 8: CIDFont Descendant for Japanese text
        $objects[8] = "<< /Type /Font /Subtype /CIDFontType0 /BaseFont /HeiseiKakuGo-W5 /CIDSystemInfo << /Registry (Adobe) /Ordering (Japan1) /Supplement 2 >> /DW 1000 >>";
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
