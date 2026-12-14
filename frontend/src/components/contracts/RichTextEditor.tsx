'use client';

import React, { forwardRef, useEffect, useImperativeHandle, useRef } from 'react';
import { CONTRACT_DOC_CSS } from '@/components/contracts/ContractPaper';
import {
    Bold, Italic, Underline, Heading1, Heading2, Heading3, Pilcrow, List, ListOrdered, AlignLeft, AlignCenter, AlignRight, AlignJustify,
    Table, Minus, Undo2, Redo2, RemoveFormatting, FileDown,
} from 'lucide-react';

function B({ on, title, children }: { on: () => void; title: string; children: React.ReactNode }) {
    return <button type="button" title={title} onMouseDown={e => { e.preventDefault(); on(); }} className="p-1.5 rounded hover:bg-slate-200 text-slate-700">{children}</button>;
}

export interface RichTextEditorHandle { insertText: (t: string) => void; insertHtml: (h: string) => void; focus: () => void; }

/**
 * Basit WYSIWYG editör (contentEditable). Sözleşme ve şablon metinleri için.
 * Son imleç konumu saklanır; değişken paletinden eklenen metin oraya yerleşir.
 */
export const RichTextEditor = forwardRef<RichTextEditorHandle, { value: string; onChange: (html: string) => void; minHeight?: number }>(
    function RichTextEditor({ value, onChange, minHeight = 600 }, ref) {
        const el = useRef<HTMLDivElement>(null);
        const last = useRef<string>('');
        const range = useRef<Range | null>(null);

        useEffect(() => {
            if (el.current && value !== last.current) {
                el.current.innerHTML = value || '<p><br></p>';
                last.current = value;
            }
        }, [value]);

        const emit = () => {
            if (!el.current) return;
            last.current = el.current.innerHTML;
            onChange(last.current);
        };
        const save = () => {
            const s = window.getSelection();
            if (s && s.rangeCount && el.current?.contains(s.anchorNode)) range.current = s.getRangeAt(0).cloneRange();
        };
        const restore = () => {
            el.current?.focus();
            const s = window.getSelection();
            if (range.current && s) { s.removeAllRanges(); s.addRange(range.current); }
        };
        const exec = (cmd: string, arg?: string) => { restore(); document.execCommand(cmd, false, arg); emit(); save(); };

        useImperativeHandle(ref, () => ({
            insertText: (t: string) => exec('insertText', t),
            insertHtml: (h: string) => exec('insertHTML', h),
            focus: () => el.current?.focus(),
        }));

        const table = () => {
            const r = Number(prompt('Satır sayısı', '3') || 0), c = Number(prompt('Sütun sayısı', '3') || 0);
            if (!r || !c || r > 60 || c > 10) return;
            const head = `<tr>${Array.from({ length: c }, (_, i) => `<th>Başlık ${i + 1}</th>`).join('')}</tr>`;
            const body = Array.from({ length: r }, () => `<tr>${'<td>&nbsp;</td>'.repeat(c)}</tr>`).join('');
            exec('insertHTML', `<table class="t"><thead>${head}</thead><tbody>${body}</tbody></table><p><br></p>`);
        };

        const sep = <span className="w-px h-5 bg-slate-300 mx-1" />;

        return (
            <div className="border rounded-xl bg-white overflow-clip">
                <style>{CONTRACT_DOC_CSS}</style>
                <div className="flex flex-wrap items-center gap-0.5 px-2 py-1.5 border-b bg-slate-50 sticky top-0 z-10">
                    <B on={() => exec('undo')} title="Geri al"><Undo2 className="w-4 h-4" /></B>
                    <B on={() => exec('redo')} title="Yinele"><Redo2 className="w-4 h-4" /></B>{sep}
                    <B on={() => exec('formatBlock', 'H1')} title="Ana başlık"><Heading1 className="w-4 h-4" /></B>
                    <B on={() => exec('formatBlock', 'H2')} title="Madde başlığı"><Heading2 className="w-4 h-4" /></B>
                    <B on={() => exec('formatBlock', 'H3')} title="Alt başlık"><Heading3 className="w-4 h-4" /></B>
                    <B on={() => exec('formatBlock', 'P')} title="Paragraf"><Pilcrow className="w-4 h-4" /></B>{sep}
                    <B on={() => exec('bold')} title="Kalın (Ctrl+B)"><Bold className="w-4 h-4" /></B>
                    <B on={() => exec('italic')} title="İtalik (Ctrl+I)"><Italic className="w-4 h-4" /></B>
                    <B on={() => exec('underline')} title="Altı çizili (Ctrl+U)"><Underline className="w-4 h-4" /></B>{sep}
                    <B on={() => exec('insertUnorderedList')} title="Madde listesi"><List className="w-4 h-4" /></B>
                    <B on={() => exec('insertOrderedList')} title="Numaralı liste"><ListOrdered className="w-4 h-4" /></B>{sep}
                    <B on={() => exec('justifyLeft')} title="Sola hizala"><AlignLeft className="w-4 h-4" /></B>
                    <B on={() => exec('justifyCenter')} title="Ortala"><AlignCenter className="w-4 h-4" /></B>
                    <B on={() => exec('justifyRight')} title="Sağa hizala"><AlignRight className="w-4 h-4" /></B>
                    <B on={() => exec('justifyFull')} title="İki yana yasla"><AlignJustify className="w-4 h-4" /></B>{sep}
                    <B on={table} title="Tablo ekle"><Table className="w-4 h-4" /></B>
                    <B on={() => exec('insertHTML', '<hr>')} title="Yatay çizgi"><Minus className="w-4 h-4" /></B>
                    <B on={() => exec('insertHTML', '<h2 style="page-break-before: always">YENİ SAYFA BAŞLIĞI</h2>')} title="Yeni sayfadan başlat (PDF)"><FileDown className="w-4 h-4" /></B>
                    <B on={() => exec('removeFormat')} title="Biçimi temizle"><RemoveFormatting className="w-4 h-4" /></B>
                </div>
                <div className="bg-slate-100 p-3 sm:p-6 overflow-x-auto">
                    <div ref={el} contentEditable suppressContentEditableWarning spellCheck
                        onInput={emit} onBlur={() => { save(); emit(); }} onKeyUp={save} onMouseUp={save}
                        className="contract-doc bg-white shadow-sm border border-slate-200 mx-auto w-full max-w-[820px] px-4 sm:px-14 py-6 sm:py-10 break-words outline-none focus:ring-2 focus:ring-blue-200"
                        style={{ minHeight }} />
                </div>
            </div>
        );
    });
