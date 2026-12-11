import React, { useState } from 'react';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import BackOfficeLayout from '@/Layouts/BackOfficeLayout';

interface BankAccountRow {
    id: string;
    name: string;
    account_number: string | null;
    branch: string | null;
    branch_code: string | null;
    swift_code: string | null;
    currency_code: string;
    is_active: boolean;
}

interface GlAccountRow {
    id: string;
    code: string;
    name: string;
}

interface Props {
    accounts: BankAccountRow[];
    linkableAccounts: GlAccountRow[];
}

export default function BankAccounts({ accounts, linkableAccounts }: Props) {
    const [showForm, setShowForm] = useState(false);
    const [linkExisting, setLinkExisting] = useState(false);
    const { flash } = usePage().props as unknown as { flash: { success: string | null } };
    const [editingId, setEditingId] = useState<string | null>(null);
    const editForm = useForm({
        name: '', account_number: '', branch: '', branch_code: '', swift_code: '',
    });
    const form = useForm({
        name: '', account_number: '', branch: '', branch_code: '', swift_code: '',
        currency_code: 'USD', gl_account_id: '',
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post('/office/bank-accounts', {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                setLinkExisting(false);
                setShowForm(false);
            },
        });
    };

    const startEdit = (a: BankAccountRow) => {
        setShowForm(false);
        editForm.clearErrors();
        editForm.setData({
            name: a.name,
            account_number: a.account_number ?? '',
            branch: a.branch ?? '',
            branch_code: a.branch_code ?? '',
            swift_code: a.swift_code ?? '',
        });
        setEditingId(a.id);
    };

    const submitEdit = (e: React.FormEvent) => {
        e.preventDefault();
        if (!editingId) return;
        editForm.put(`/office/bank-accounts/${editingId}`, {
            preserveScroll: true,
            onSuccess: () => setEditingId(null),
        });
    };

    const deactivate = (id: string) => {
        if (!confirm('Deactivate this bank account? Its history stays intact.')) return;
        form.post(`/office/bank-accounts/${id}/deactivate`, { preserveScroll: true });
    };

    return (
        <BackOfficeLayout>
            <Head title="Bank Accounts" />

            <div className="mb-6 flex items-start justify-between">
                <div>
                    <h1 className="text-2xl font-bold text-slate-900 tracking-tight">Bank Accounts</h1>
                    <p className="text-sm text-slate-500 mt-1">
                        Named bank accounts selectable wherever a payment is made by bank transfer — each has its own
                        cash book.
                    </p>
                </div>
                <button onClick={() => { setEditingId(null); setShowForm((v) => !v); }} className="btn-primary py-2 px-4">
                    {showForm ? 'Cancel' : 'Add Bank Account'}
                </button>
            </div>

            {flash?.success && (
                <div className="mb-6 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">
                    {flash.success}
                </div>
            )}

            {editingId && (
                <form onSubmit={submitEdit} className="mb-6 bg-white rounded-2xl border border-slate-100 shadow-sm p-5 grid grid-cols-1 sm:grid-cols-4 gap-4">
                    <div className="sm:col-span-2">
                        <label className="text-xs font-semibold text-slate-500">Account name</label>
                        <input
                            type="text" required
                            value={editForm.data.name}
                            onChange={(e) => editForm.setData('name', e.target.value)}
                            className="mt-1 w-full text-sm rounded-xl border border-slate-200 px-3 py-2 focus:outline-none focus:ring-2 focus:ring-emerald-500"
                        />
                        {editForm.errors.name && <p className="text-xs text-red-500 mt-1">{editForm.errors.name}</p>}
                    </div>
                    <div>
                        <label className="text-xs font-semibold text-slate-500">Account number</label>
                        <input
                            type="text"
                            value={editForm.data.account_number}
                            onChange={(e) => editForm.setData('account_number', e.target.value)}
                            className="mt-1 w-full text-sm rounded-xl border border-slate-200 px-3 py-2 focus:outline-none focus:ring-2 focus:ring-emerald-500"
                        />
                        {editForm.errors.account_number && <p className="text-xs text-red-500 mt-1">{editForm.errors.account_number}</p>}
                    </div>
                    <div>
                        <label className="text-xs font-semibold text-slate-500">Branch</label>
                        <input
                            type="text"
                            value={editForm.data.branch}
                            onChange={(e) => editForm.setData('branch', e.target.value)}
                            className="mt-1 w-full text-sm rounded-xl border border-slate-200 px-3 py-2 focus:outline-none focus:ring-2 focus:ring-emerald-500"
                        />
                        {editForm.errors.branch && <p className="text-xs text-red-500 mt-1">{editForm.errors.branch}</p>}
                    </div>
                    <div>
                        <label className="text-xs font-semibold text-slate-500">Branch code</label>
                        <input
                            type="text"
                            value={editForm.data.branch_code}
                            onChange={(e) => editForm.setData('branch_code', e.target.value)}
                            className="mt-1 w-full text-sm rounded-xl border border-slate-200 px-3 py-2 focus:outline-none focus:ring-2 focus:ring-emerald-500"
                        />
                        {editForm.errors.branch_code && <p className="text-xs text-red-500 mt-1">{editForm.errors.branch_code}</p>}
                    </div>
                    <div>
                        <label className="text-xs font-semibold text-slate-500">SWIFT code</label>
                        <input
                            type="text"
                            value={editForm.data.swift_code}
                            onChange={(e) => editForm.setData('swift_code', e.target.value)}
                            className="mt-1 w-full text-sm rounded-xl border border-slate-200 px-3 py-2 focus:outline-none focus:ring-2 focus:ring-emerald-500"
                        />
                        {editForm.errors.swift_code && <p className="text-xs text-red-500 mt-1">{editForm.errors.swift_code}</p>}
                    </div>
                    <p className="sm:col-span-4 text-xs text-slate-400">
                        Currency and the linked GL account can't be changed — existing postings depend on them.
                    </p>
                    <div className="sm:col-span-4 flex gap-3">
                        <button type="submit" disabled={editForm.processing} className="btn-primary py-2 px-6 disabled:opacity-50">
                            {editForm.processing ? 'Saving…' : 'Save Changes'}
                        </button>
                        <button type="button" onClick={() => setEditingId(null)} className="text-sm font-semibold text-slate-500 hover:underline">
                            Cancel
                        </button>
                    </div>
                </form>
            )}

            {showForm && (
                <form onSubmit={submit} className="mb-6 bg-white rounded-2xl border border-slate-100 shadow-sm p-5 grid grid-cols-1 sm:grid-cols-4 gap-4">
                    <div className="sm:col-span-2">
                        <label className="text-xs font-semibold text-slate-500">Account name</label>
                        <input
                            type="text" required placeholder="e.g. CBZ Main Account"
                            value={form.data.name}
                            onChange={(e) => form.setData('name', e.target.value)}
                            className="mt-1 w-full text-sm rounded-xl border border-slate-200 px-3 py-2 focus:outline-none focus:ring-2 focus:ring-emerald-500"
                        />
                        {form.errors.name && <p className="text-xs text-red-500 mt-1">{form.errors.name}</p>}
                    </div>
                    <div>
                        <label className="text-xs font-semibold text-slate-500">Account number</label>
                        <input
                            type="text"
                            value={form.data.account_number}
                            onChange={(e) => form.setData('account_number', e.target.value)}
                            className="mt-1 w-full text-sm rounded-xl border border-slate-200 px-3 py-2 focus:outline-none focus:ring-2 focus:ring-emerald-500"
                        />
                    </div>
                    <div>
                        <label className="text-xs font-semibold text-slate-500">Branch</label>
                        <input
                            type="text"
                            value={form.data.branch}
                            onChange={(e) => form.setData('branch', e.target.value)}
                            className="mt-1 w-full text-sm rounded-xl border border-slate-200 px-3 py-2 focus:outline-none focus:ring-2 focus:ring-emerald-500"
                        />
                    </div>
                    <div>
                        <label className="text-xs font-semibold text-slate-500">Branch code</label>
                        <input
                            type="text"
                            value={form.data.branch_code}
                            onChange={(e) => form.setData('branch_code', e.target.value)}
                            className="mt-1 w-full text-sm rounded-xl border border-slate-200 px-3 py-2 focus:outline-none focus:ring-2 focus:ring-emerald-500"
                        />
                    </div>
                    <div>
                        <label className="text-xs font-semibold text-slate-500">SWIFT code</label>
                        <input
                            type="text"
                            value={form.data.swift_code}
                            onChange={(e) => form.setData('swift_code', e.target.value)}
                            className="mt-1 w-full text-sm rounded-xl border border-slate-200 px-3 py-2 focus:outline-none focus:ring-2 focus:ring-emerald-500"
                        />
                    </div>
                    <div className="sm:col-span-4">
                        <label className="flex items-center gap-1.5 text-xs text-slate-600">
                            <input
                                type="checkbox" checked={linkExisting}
                                onChange={(e) => {
                                    setLinkExisting(e.target.checked);
                                    if (!e.target.checked) form.setData('gl_account_id', '');
                                }}
                            />
                            Link to an existing GL account instead of creating a new one
                        </label>
                        {linkExisting && (
                            <select
                                required
                                value={form.data.gl_account_id}
                                onChange={(e) => form.setData('gl_account_id', e.target.value)}
                                className="mt-2 w-full sm:w-auto text-sm rounded-xl border border-slate-200 px-3 py-2 focus:outline-none focus:ring-2 focus:ring-emerald-500"
                            >
                                <option value="">Select an account…</option>
                                {linkableAccounts.map((a) => (
                                    <option key={a.id} value={a.id}>{a.code} — {a.name}</option>
                                ))}
                            </select>
                        )}
                        {form.errors.gl_account_id && <p className="text-xs text-red-500 mt-1">{form.errors.gl_account_id}</p>}
                    </div>
                    <div className="sm:col-span-4">
                        <button type="submit" disabled={form.processing} className="btn-primary py-2 px-6 disabled:opacity-50">
                            {form.processing ? 'Saving…' : 'Add Bank Account'}
                        </button>
                    </div>
                </form>
            )}

            <div className="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden">
                <table className="w-full text-sm">
                    <thead>
                        <tr className="text-left text-xs font-semibold text-slate-400 uppercase tracking-wide">
                            <th className="px-5 py-2.5">Name</th>
                            <th className="px-5 py-2.5">Account Number</th>
                            <th className="px-5 py-2.5">Branch</th>
                            <th className="px-5 py-2.5">Currency</th>
                            <th className="px-5 py-2.5">Status</th>
                            <th className="px-5 py-2.5" />
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-50">
                        {accounts.map((a) => (
                            <tr key={a.id}>
                                <td className="px-5 py-3 text-slate-800 font-medium">
                                    <Link href={`/office/bank-accounts/${a.id}/cash-book`} className="hover:underline">
                                        {a.name}
                                    </Link>
                                </td>
                                <td className="px-5 py-3 text-slate-500">{a.account_number ?? '—'}</td>
                                <td className="px-5 py-3 text-slate-500">{a.branch ?? '—'}</td>
                                <td className="px-5 py-3 text-slate-500">{a.currency_code}</td>
                                <td className="px-5 py-3">
                                    <span className={`text-xs font-semibold px-2 py-0.5 rounded-full ${a.is_active ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500'}`}>
                                        {a.is_active ? 'Active' : 'Inactive'}
                                    </span>
                                </td>
                                <td className="px-5 py-3 text-right">
                                    <button onClick={() => startEdit(a)} className="text-xs font-semibold text-emerald-600 hover:underline mr-4">
                                        Edit
                                    </button>
                                    {a.is_active && (
                                        <button onClick={() => deactivate(a.id)} className="text-xs font-semibold text-red-500 hover:underline">
                                            Deactivate
                                        </button>
                                    )}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
                {accounts.length === 0 && (
                    <p className="px-5 py-10 text-center text-sm text-slate-400">No bank accounts yet.</p>
                )}
            </div>
        </BackOfficeLayout>
    );
}
