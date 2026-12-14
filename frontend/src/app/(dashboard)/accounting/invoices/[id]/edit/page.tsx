'use client';

import React from 'react';
import { useParams } from 'next/navigation';
import { InvoiceEditor } from '@/components/accounting/InvoiceEditor';

export default function EditInvoicePage() {
    const { id } = useParams<{ id: string }>();
    return <InvoiceEditor invoiceId={Number(id)} />;
}
