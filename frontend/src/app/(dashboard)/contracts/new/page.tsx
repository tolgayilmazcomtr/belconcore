'use client';

import React, { Suspense, useMemo } from 'react';
import { useSearchParams } from 'next/navigation';
import { ContractWizard } from '@/components/contracts/ContractWizard';

function NewContract() {
    const sp = useSearchParams();
    const initial = useMemo(() => ({
        type: sp.get('type'), template_id: sp.get('template_id'), customer_id: sp.get('customer_id'),
        account_id: sp.get('account_id'), unit_id: sp.get('unit_id'), from: sp.get('from'),
    }), [sp]);
    return <ContractWizard initial={initial} />;
}

export default function NewContractPage() {
    return <Suspense fallback={null}><NewContract /></Suspense>;
}
