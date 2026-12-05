/**
 * Offer-letter send/bulk helpers: template-only placeholders + lead autofill.
 */

import { extractPlaceholderKeys } from '@/modules/docForms/types';
import { OFFER_PLACEHOLDER_DEFS } from '@/components/templates/PlaceholderPalette';
import { parseFormLeadNotes } from '@/lib/parseFormLeadNotes';

export type OfferMailCfg = {
  mail_subject: string;
  mail_body: string;
  recipient_email_placeholder: string;
  pdf_filename_pattern: string;
};

/** Keys auto-filled (do not require manual entry / bulk columns). */
export const OFFER_AUTO_PLACEHOLDER_KEYS = new Set(['date', 'ref_number', 'letterhead_url']);

/** Maps {{placeholder}} → sendForm field name when it lives on sendForm. */
export const OFFER_SEND_FORM_KEY_MAP: Record<string, string> = {
  candidate_name: 'recipient_name',
  recipient_name: 'recipient_name',
  name: 'recipient_name',
  recipient_email: 'recipient_email',
  email: 'recipient_email',
  role_title: 'role_title',
  company_name: 'company_name',
  company: 'company_name',
  department: 'department',
  start_date: 'start_date',
  start: 'start_date',
  from: 'start_date',
  salary: 'salary',
  reporting_to: 'reporting_to',
  deadline: 'deadline',
  sender_name: 'sender_name',
  sender_title: 'sender_title',
  sender_email: 'sender_email',
  company_address: 'company_address',
  company_website: 'company_website',
  company_phone: 'company_phone',
  ref_number: 'ref_number',
  work_location: 'work_location',
  employment_type: 'employment_type',
  probation_period: 'probation_period',
};

export function canonicalOfferPlaceholderKey(raw: string): string {
  const lower = String(raw || '')
    .trim()
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '_')
    .replace(/^_|_$/g, '');
  const aliases: Record<string, string> = {
    name: 'candidate_name',
    full_name: 'candidate_name',
    recipient_name: 'candidate_name',
    candidate_name: 'candidate_name',
    email: 'recipient_email',
    recipient_email: 'recipient_email',
    start: 'start_date',
    start_date: 'start_date',
    from: 'start_date',
    joining_date: 'start_date',
    end: 'end',
    end_date: 'end',
    to: 'end',
    company: 'company_name',
    company_name: 'company_name',
    date: 'date',
    ref_number: 'ref_number',
    letterhead_url: 'letterhead_url',
  };
  return aliases[lower] || lower;
}

export function lookupOfferPlaceholderValue(raw: string, values: Record<string, string>): string | undefined {
  const canon = canonicalOfferPlaceholderKey(raw);
  if (!canon) return undefined;
  const direct = values?.[canon];
  if (direct != null && String(direct).trim() !== '') return String(direct);
  for (const [k, v] of Object.entries(values || {})) {
    if (k === canon) continue;
    if (canonicalOfferPlaceholderKey(k) !== canon) continue;
    if (v != null && String(v).trim() !== '') return String(v);
  }
  return undefined;
}

/**
 * Hand-typed names like {{Joining Date}} or {{shift-time}} become {{joining_date}} / {{shift_time}},
 * so they are asked for and filled like any other placeholder. Names already made of
 * letters, digits and _ are left exactly as written.
 */
export function normalizeOfferPlaceholderTokens(text: string): string {
  return String(text || '').replace(
    /\{\{\s*((?:[A-Za-z0-9_.\- \u00a0]|&nbsp;)+?)\s*\}\}/gi,
    (full: string, inner: string) => {
      if (/^[A-Za-z0-9_]+$/.test(inner)) return full;
      const key = inner
        .replace(/&nbsp;/gi, ' ')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '_')
        .replace(/^_+|_+$/g, '');
      return key && /[a-z]/.test(key) ? `{{${key}}}` : full;
    },
  );
}

/** Replace {{tokens}} using canonical keys so Start/start share one value. */
export function applyOfferPlaceholders(text: string, values: Record<string, string>): string {
  return normalizeOfferPlaceholderTokens(text).replace(/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/g, (full, key: string) => {
    const v = lookupOfferPlaceholderValue(key, values);
    return v !== undefined ? v : full;
  });
}

/** Escape a value for insertion into HTML text/content context. */
export function escapeOfferHtmlText(value: string): string {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;');
}

/** Escape a value for insertion into a quoted HTML attribute value. */
export function escapeOfferHtmlAttr(value: string): string {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

/** Only these URL schemes (plus relative/fragment URLs) are allowed for URL-bearing placeholders. */
const OFFER_SAFE_URL_SCHEME_RE =
  /^(?:https?:\/\/|mailto:|tel:|data:image\/(?:png|jpe?g|gif|webp|svg\+xml);base64,)/i;

/**
 * Validate/neutralize a value destined for a URL-bearing attribute (src, href, …).
 * Relative paths and fragment links pass through; disallowed schemes (javascript:, vbscript:,
 * data:text/html, etc.) are dropped to an empty string rather than rendered.
 */
export function sanitizeOfferUrlValue(raw: string): string {
  const v = String(raw ?? '').trim();
  if (!v) return '';
  // eslint-disable-next-line no-control-regex -- intentionally matching control chars to reject them
  if (/[\x00-\x1f]/.test(v)) return '';
  if (/^(?:\/|\.\.?\/|#)/.test(v)) return v;
  if (/^[a-zA-Z][a-zA-Z0-9+.-]*:/.test(v)) {
    return OFFER_SAFE_URL_SCHEME_RE.test(v) ? v : '';
  }
  return v;
}

const OFFER_URL_ATTR_NAME_RE = /\b(?:src|href|action|formaction|poster|background)$/i;

/**
 * HTML-safe placeholder substitution for contexts that render as real HTML
 * (letter body, mail body, preview, PDF, print). Candidate/lead values are
 * escaped for the context they land in — HTML text, a quoted attribute, or a
 * URL-bearing attribute — so they can never break out of the template markup
 * or introduce executable content. The trusted template HTML itself (tags,
 * attributes, scripts an HR admin authored) is left untouched.
 */
export function applyOfferPlaceholdersHtml(text: string, values: Record<string, string>): string {
  let out = normalizeOfferPlaceholderTokens(text);

  // Pass 1: an attribute value that is *only* a placeholder, on a URL-bearing
  // attribute (src="{{letterhead_url}}") — validate the scheme, then attr-escape.
  out = out.replace(
    /((?:\bsrc|\bhref|\baction|\bformaction|\bposter|\bbackground)\s*=\s*)(["'])\s*\{\{\s*([a-zA-Z0-9_]+)\s*\}\}\s*\2/gi,
    (full: string, prefix: string, quote: string, key: string) => {
      const v = lookupOfferPlaceholderValue(key, values);
      if (v === undefined) return full;
      const safeUrl = sanitizeOfferUrlValue(v);
      return `${prefix}${quote}${escapeOfferHtmlAttr(safeUrl)}${quote}`;
    },
  );

  // Pass 2: any placeholder still sitting inside a quoted attribute value
  // (mixed content, or a non-URL attribute) — attribute-escape so it can
  // never close the quote / inject a new attribute or event handler.
  out = out.replace(
    /(=\s*)(["'])((?:(?!\2)[\s\S])*?)\2/g,
    (full: string, eq: string, quote: string, inner: string, offset: number, whole: string) => {
      if (!inner.includes('{{')) return full;
      const attrNameMatch = /([a-zA-Z0-9-:]+)\s*$/.exec(whole.slice(0, offset));
      const attrName = attrNameMatch ? attrNameMatch[1] : '';
      const isUrlAttr = OFFER_URL_ATTR_NAME_RE.test(attrName);
      const replaced = inner.replace(/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/g, (m: string, key: string) => {
        const v = lookupOfferPlaceholderValue(key, values);
        if (v === undefined) return m;
        return escapeOfferHtmlAttr(isUrlAttr ? sanitizeOfferUrlValue(v) : v);
      });
      return `${eq}${quote}${replaced}${quote}`;
    },
  );

  // Pass 3: remaining placeholders are in HTML text/content context — entity-escape.
  out = out.replace(/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/g, (full: string, key: string) => {
    const v = lookupOfferPlaceholderValue(key, values);
    return v !== undefined ? escapeOfferHtmlText(v) : full;
  });

  return stripEmptyOfferLetterheadImages(out);
}

/**
 * A page with no background image still has <img class="letterhead-bg" src="{{letterhead_url}}">
 * (or src=""). Browsers and Dompdf draw that as a broken-image icon in the top corner, so drop it.
 */
export function stripEmptyOfferLetterheadImages(html: string): string {
  return String(html || '').replace(/<img\b[^>]*>/gi, (tag: string) => {
    if (!/\bclass\s*=\s*["'][^"']*\bletterhead-bg\b/i.test(tag)) return tag;
    const src = /\bsrc\s*=\s*(["'])([\s\S]*?)\1/i.exec(tag);
    const v = src ? src[2].trim() : '';
    return v === '' || /^\{\{[^}]*\}\}$/.test(v) ? '' : tag;
  });
}

/** Bulk candidate row field keys (not extras). */
export const OFFER_BULK_CANDIDATE_KEYS = new Set([
  'candidate_name',
  'recipient_email',
  'role_title',
  'department',
  'start_date',
  'salary',
  'reporting_to',
  'work_location',
  'employment_type',
  'probation_period',
  'deadline',
]);

export const OFFER_COMPANY_SENDER_KEYS = new Set([
  'company_name',
  'company_address',
  'company_website',
  'company_phone',
  'sender_name',
  'sender_title',
  'sender_email',
]);

const LABEL_BY_KEY: Record<string, string> = Object.fromEntries(
  OFFER_PLACEHOLDER_DEFS.map((d) => [d.key, d.label]),
);

export function offerPlaceholderLabel(key: string): string {
  if (LABEL_BY_KEY[key]) return LABEL_BY_KEY[key];
  if (key === 'candidate_name' || key === 'recipient_name') return 'Candidate name';
  if (key === 'recipient_email') return 'Candidate email';
  return key.replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase());
}

/** Placeholders the letter form must fill: letter HTML only (not mail-only tokens). */
export function getOfferTemplatePlaceholderKeys(
  htmlContent: string,
  mail: OfferMailCfg,
): string[] {
  const found = new Set<string>();
  // The letter, plus the email subject/body and PDF file name: a placeholder used only
  // in the email must still be asked for, or it goes out as raw {{text}}.
  const sources = [htmlContent, mail.mail_subject, mail.mail_body, mail.pdf_filename_pattern].map((t) =>
    normalizeOfferPlaceholderTokens(t || ''),
  );
  for (const raw of extractPlaceholderKeys(...sources)) {
    const canon = canonicalOfferPlaceholderKey(raw);
    if (!canon || OFFER_AUTO_PLACEHOLDER_KEYS.has(canon)) continue;
    found.add(canon);
  }
  const emailKey = canonicalOfferPlaceholderKey(
    String(mail.recipient_email_placeholder || 'recipient_email').replace(/^\{\{\s*|\s*\}\}$/g, ''),
  );
  if (emailKey && !OFFER_AUTO_PLACEHOLDER_KEYS.has(emailKey)) found.add(emailKey);

  const order = [
    'candidate_name',
    'recipient_email',
    'role_title',
    'start_date',
    'end',
    'company_name',
  ];
  const ordered: string[] = [];
  for (const k of order) {
    if (found.has(k)) {
      ordered.push(k);
      found.delete(k);
    }
  }
  return [...ordered, ...[...found].sort()];
}

/** Keys the user must fill (excludes auto date). */
export function getOfferRequiredPlaceholderKeys(keys: string[]): string[] {
  return keys.filter((k) => !OFFER_AUTO_PLACEHOLDER_KEYS.has(k));
}

export function getOfferPlaceholderValue(
  key: string,
  sendForm: Record<string, string>,
  extras: Record<string, string>,
): string {
  const canon = canonicalOfferPlaceholderKey(key);
  const formKey = OFFER_SEND_FORM_KEY_MAP[canon] || OFFER_SEND_FORM_KEY_MAP[key];
  if (formKey) return String(sendForm[formKey] ?? '').trim();
  const fromExtras = lookupOfferPlaceholderValue(canon, extras);
  return fromExtras !== undefined ? fromExtras.trim() : String(extras[key] ?? extras[canon] ?? '').trim();
}

export function findMissingOfferPlaceholders(
  keys: string[],
  sendForm: Record<string, string>,
  extras: Record<string, string>,
): string[] {
  return getOfferRequiredPlaceholderKeys(keys).filter(
    (k) => !getOfferPlaceholderValue(k, sendForm, extras),
  );
}

function normKey(k: string): string {
  return String(k || '')
    .trim()
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '_')
    .replace(/^_|_$/g, '');
}

/**
 * Map a CRM lead (and form answers in notes) onto template placeholder keys.
 * Only returns keys that exist in `templateKeys` and have a non-empty value.
 */
export function mapLeadToOfferPlaceholderValues(
  lead: any,
  templateKeys: string[],
): Record<string, string> {
  const wanted = new Set(templateKeys);
  const parsed = parseFormLeadNotes(lead?.notes);
  const pool: Record<string, string> = {};

  const put = (key: string, value: unknown) => {
    const v = String(value ?? '').trim();
    if (!v || v === '0000000000') return;
    const nk = normKey(key);
    if (!nk) return;
    if (pool[nk] === undefined) pool[nk] = v;
  };

  put('name', lead?.name);
  put('candidate_name', lead?.name);
  put('recipient_name', lead?.name);
  put('email', lead?.email);
  put('recipient_email', lead?.email);
  put('phone', lead?.phone);
  put('college', lead?.college);
  put('company', lead?.company);
  put('year_of_study', lead?.year_of_study);
  put('course_interest', lead?.course_interest);
  put('source', lead?.source);

  for (const [k, v] of Object.entries(parsed.answers || {})) {
    put(k, v);
  }

  // Aliases frequently used in templates
  if (pool.email) put('recipient_email', pool.email);
  if (pool.name) {
    put('candidate_name', pool.name);
    put('recipient_name', pool.name);
  }
  if (pool.course_interest) put('role_title', pool.course_interest);
  if (pool.company) put('company_name', pool.company);
  if (pool.college) put('college', pool.college);

  const out: Record<string, string> = {};
  for (const key of templateKeys) {
    if (!wanted.has(key)) continue;
    const nk = normKey(key);
    const v = pool[nk] || pool[key] || '';
    if (v) out[key] = v;
  }

  // Always map name/email into both aliases when template uses either
  if (lead?.name) {
    if (wanted.has('candidate_name')) out.candidate_name = String(lead.name).trim();
    if (wanted.has('recipient_name')) out.recipient_name = String(lead.name).trim();
  }
  if (lead?.email) {
    if (wanted.has('recipient_email')) out.recipient_email = String(lead.email).trim();
  }

  return out;
}

export function applyMappedValuesToSendState(
  mapped: Record<string, string>,
  sendForm: Record<string, string>,
  extras: Record<string, string>,
): { sendForm: Record<string, string>; extras: Record<string, string> } {
  const nextForm = { ...sendForm };
  const nextExtras = { ...extras };
  for (const [key, value] of Object.entries(mapped)) {
    const formKey = OFFER_SEND_FORM_KEY_MAP[canonicalOfferPlaceholderKey(key)] || OFFER_SEND_FORM_KEY_MAP[key];
    if (formKey) {
      nextForm[formKey] = value;
    } else {
      nextExtras[key] = value;
    }
  }
  return { sendForm: nextForm, extras: nextExtras };
}

export function applyMappedValuesToBulkRow(
  mapped: Record<string, string>,
  row: Record<string, string>,
  extras: Record<string, string>,
): { row: Record<string, string>; extras: Record<string, string> } {
  const nextRow = { ...row };
  const nextExtras = { ...extras };
  for (const [key, value] of Object.entries(mapped)) {
    const canon = canonicalOfferPlaceholderKey(key);
    if (canon === 'recipient_name' || canon === 'candidate_name') {
      nextRow.candidate_name = value;
      continue;
    }
    const bulkKey = OFFER_BULK_CANDIDATE_KEYS.has(canon) ? canon : (OFFER_BULK_CANDIDATE_KEYS.has(key) ? key : '');
    if (bulkKey) {
      nextRow[bulkKey] = value;
    } else if (!OFFER_COMPANY_SENDER_KEYS.has(canon) && canon !== 'date' && canon !== 'ref_number') {
      nextExtras[canon] = value;
    }
  }
  return { row: nextRow, extras: nextExtras };
}
