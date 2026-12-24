<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Invoice;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Magento\Sales\Model\Order\Creditmemo;

final class CreditEligibility
{
    /** Check fields already present on a grid or account row without loading the invoice. */
    public static function issue(Creditmemo $credit): ?Phrase
    {
        if (!(int)$credit->getId() || (int)$credit->getState() !== Creditmemo::STATE_REFUNDED) {
            return __('Only saved, refunded Magento credit memos can be exported as credit notes.');
        }
        if ((int)$credit->getInvoiceId() < 1) {
            return __('The credit memo needs a valid original invoice recorded for the same order and store.');
        }
        try {
            foreach (['adjustment', 'adjustment_positive', 'adjustment_negative', 'base_adjustment',
                'base_adjustment_positive', 'base_adjustment_negative'] as $field) {
                if (Amounts::read($credit->getData($field), __('credit memo adjustment'), true)) {
                    return __('Credit memos with manual refund adjustments require separate handling.');
                }
            }
        } catch (LocalizedException) {
            return __('Review the adjustment amounts before exporting this credit memo.');
        }
        return null;
    }
}
