'use client';

import React from 'react';
import { useParams } from 'next/navigation';
import { VoucherEditor } from '@/components/accounting/VoucherEditor';

export default function EditVoucherPage() {
    const { id } = useParams<{ id: string }>();
    return <VoucherEditor voucherId={Number(id)} />;
}
