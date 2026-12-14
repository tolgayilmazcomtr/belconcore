'use client';

import React, { Suspense } from 'react';
import { useSearchParams } from 'next/navigation';
import { VoucherEditor } from '@/components/accounting/VoucherEditor';

function NewVoucher() {
    const sp = useSearchParams();
    const n = (k: string) => (sp.get(k) ? Number(sp.get(k)) : undefined);
    return <VoucherEditor initialDirection={sp.get('direction') === 'receipt' ? 'receipt' : 'payment'} initialAccountId={n('account_id')} initialInvoiceId={n('invoice_id')} />;
}

export default function NewVoucherPage() {
    return <Suspense fallback={null}><NewVoucher /></Suspense>;
}
