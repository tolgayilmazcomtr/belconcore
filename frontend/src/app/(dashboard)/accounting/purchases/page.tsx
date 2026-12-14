'use client';

import { InvoiceList } from '@/components/accounting/InvoiceList';

export default function PurchaseInvoicesPage() {
    return <div className="max-w-[1500px] mx-auto w-full px-4 pt-6 pb-10 overflow-y-auto"><InvoiceList type="purchase" /></div>;
}
