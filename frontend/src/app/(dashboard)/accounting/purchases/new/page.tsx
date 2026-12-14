'use client';

import { InvoiceEditor } from '@/components/accounting/InvoiceEditor';

export default function NewPurchaseInvoicePage() {
    return <InvoiceEditor initialType="purchase" />;
}
