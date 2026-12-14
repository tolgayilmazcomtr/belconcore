'use client';

import React, { Suspense } from 'react';
import { useSearchParams } from 'next/navigation';
import { InvoiceEditor } from '@/components/accounting/InvoiceEditor';

function NewInvoice() {
    const sp = useSearchParams();
    const type = sp.get('type') === 'sales' ? 'sales' : 'purchase';
    const kind = sp.get('kind') === 'return' ? 'return' : 'normal';
    const acc = sp.get('account_id');
    return <InvoiceEditor initialType={type} initialKind={kind} initialAccountId={acc ? Number(acc) : undefined} />;
}

export default function NewInvoicePage() {
    return <Suspense fallback={null}><NewInvoice /></Suspense>;
}
