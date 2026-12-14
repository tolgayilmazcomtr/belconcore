'use client';

import React from 'react';

/** Sözleşme metnini A4 kâğıt görünümünde gösterir (PDF ile aynı tipografi) */
export const CONTRACT_DOC_CSS = `
.contract-doc { font-family: 'DejaVu Sans', 'Segoe UI', Arial, sans-serif; font-size: 12.5px; line-height: 1.55; color: #1e293b; }
.contract-doc h1 { font-size: 18px; text-align: center; margin: 0 0 12px; line-height: 1.35; font-weight: 700; color: #0f172a; }
.contract-doc h1 small { font-size: 13px; font-weight: 400; }
.contract-doc h2 { font-size: 14px; margin: 16px 0 6px; font-weight: 700; color: #0f172a; }
.contract-doc h3 { font-size: 13px; margin: 12px 0 5px; font-weight: 700; }
.contract-doc p { margin: 0 0 7px; text-align: justify; }
.contract-doc ul { list-style: disc; margin: 0 0 8px 22px; }
.contract-doc ol { list-style: decimal; margin: 0 0 8px 22px; }
.contract-doc table { width: 100%; border-collapse: collapse; margin: 6px 0 10px; }
.contract-doc table.t th, .contract-doc table.t td { border: 1px solid #94a3b8; padding: 5px 7px; vertical-align: top; text-align: left; }
.contract-doc table.t th { background: #f1f5f9; font-weight: 700; }
.contract-doc .eksik { background: #fef3c7; color: #92400e; border-radius: 3px; padding: 0 3px; font-size: 0.92em; }
.contract-doc [style*="page-break-before"] { border-top: 2px dashed #cbd5e1; padding-top: 14px; margin-top: 22px; }
`;

export function ContractPaper({ html, className = '' }: { html: string; className?: string }) {
    return (
        <div className={`bg-slate-100 rounded-xl p-3 sm:p-6 overflow-x-auto ${className}`}>
            <style>{CONTRACT_DOC_CSS}</style>
            <div className="contract-doc bg-white shadow-sm border border-slate-200 mx-auto w-full max-w-[820px] px-4 sm:px-14 py-6 sm:py-10 min-h-[400px] sm:min-h-[600px] break-words"
                dangerouslySetInnerHTML={{ __html: html || '<p style="color:#94a3b8">Metin yok.</p>' }} />
        </div>
    );
}
