export type ImportStatus = 'analyzed' | 'pending_review' | 'rejected' | 'imported' | 'undone';

export type ImportSheet = 'patients' | 'treatments' | 'sessions';

export type ImportDecision = 'create' | 'skip' | 'link';

export interface ImportMessage {
    field: string | null;
    message: string;
    column?: string | null;
}

export interface ImportSummary {
    rows: Record<ImportSheet, number>;
    errors: number;
    warnings: number;
    duplicates: number;
    pending_decisions: number;
    create: { patients: number; linked: number; treatments: number; sessions: number };
    skipped: Record<ImportSheet, number>;
    analyzed_at: string;
}

export interface ImportBatch {
    id: number;
    status: ImportStatus;
    original_name: string;
    center?: { id: number; name: string };
    created_by?: string | null;
    created_at: string;
    reviewed_by?: string | null;
    reviewed_at: string | null;
    rejection_reason: string | null;
    imported_by?: string | null;
    imported_at: string | null;
    undone_at: string | null;
    summary: ImportSummary | null;
    ready: boolean;
    file_errors: ImportMessage[];
    file_warnings: ImportMessage[];
}

export interface ImportRow {
    id: number;
    sheet: ImportSheet;
    row_number: number;
    reference: string | null;
    label: string;
    phone: string | null;
    errors: ImportMessage[];
    warnings: ImportMessage[];
    decision: ImportDecision | null;
    duplicate: {
        id: number;
        name: string;
        phone: string | null;
        city: string | null;
        birth_date: string | null;
        patient_number: string | null;
    } | null;
}

export const IMPORT_STATUS_COLORS: Record<ImportStatus, string> = {
    analyzed: 'info',
    pending_review: 'warning',
    rejected: 'error',
    imported: 'success',
    undone: 'secondary',
};
