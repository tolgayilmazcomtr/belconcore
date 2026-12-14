'use client';

import React from 'react';
import { useParams } from 'next/navigation';
import { ContractWizard } from '@/components/contracts/ContractWizard';

export default function EditContractPage() {
    const { id } = useParams<{ id: string }>();
    return <ContractWizard contractId={Number(id)} />;
}
