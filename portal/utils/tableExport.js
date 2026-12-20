/**
 * Export of a table of data (the charts of the Trends tab) to CSV or Excel (.xlsx),
 * written in the browser from the data already shown: no route of the API.
 *
 * A table is a list of columns and a list of rows of raw values:
 * - columns: `{label, type}`, type `text`, `month` ("YYYY-MM"), `amount` or `number`;
 * - rows: one array per row, a value per column (`null` = empty cell).
 *
 * @module tableExport
 */

import { createZip } from './zip.js';

/** Characters a spreadsheet reads as the start of a formula in a CSV cell */
const FORMULA_START = /^[=+\-@\t\r]/;

/** Characters refused in the name of an Excel sheet, and its longest name */
const SHEET_NAME_FORBIDDEN = /[[\]:*?/\\]/g;
const SHEET_NAME_MAX = 31;

/**
 * Decimal separator of a locale: "," in French, "." in English
 * @param {string} locale - Locale code (e.g., 'fr-FR')
 * @returns {string}
 */
export function decimalSeparator(locale) {
    const part = new Intl.NumberFormat(locale).formatToParts(1.5).find(p => p.type === 'decimal');
    return part ? part.value : '.';
}

/**
 * Number of a cell: a finite number, else null
 * @param {*} value - Raw value
 * @returns {number|null}
 */
function numberOf(value) {
    if (value === null || value === undefined || value === '') {
        return null;
    }
    const number = Number(value);
    return Number.isFinite(number) ? number : null;
}

/**
 * Text of a CSV cell, quoted when needed; a text that a spreadsheet would run as a
 * formula starts with an apostrophe
 * @param {*} value - Raw value
 * @param {string} type - Type of the column
 * @param {{separator: string, decimal: string}} format - Separators
 * @returns {string}
 */
function csvCell(value, type, format) {
    let text;
    if (type === 'amount' || type === 'number') {
        const number = numberOf(value);
        text = number === null ? '' : (type === 'amount' ? number.toFixed(2) : String(number)).replace('.', format.decimal);
    } else {
        text = value === null || value === undefined ? '' : String(value);
        if (type === 'text' && FORMULA_START.test(text)) {
            text = `'${text}`;
        }
    }
    return /["\n\r]/.test(text) || text.includes(format.separator) ? `"${text.replace(/"/g, '""')}"` : text;
}

/**
 * CSV of a table: separator ";" where the decimal separator is a comma (as Excel opens
 * it in French), else ","; lines ended by CRLF
 * @param {Array<{label: string, type: string}>} columns - Columns
 * @param {Array<Array<*>>} rows - Rows
 * @param {string} [locale] - Locale of the numbers
 * @returns {string}
 */
export function toCsv(columns, rows, locale = 'fr-FR') {
    const decimal = decimalSeparator(locale);
    const format = { decimal, separator: decimal === ',' ? ';' : ',' };
    const lines = [
        columns.map(column => csvCell(column.label, 'text', format)),
        ...rows.map(row => columns.map((column, i) => csvCell(row[i], column.type, format)))
    ];
    return lines.map(cells => cells.join(format.separator)).join('\r\n') + '\r\n';
}

/**
 * CSV file of a table, with a byte order mark so that Excel reads it as UTF-8
 * @param {Array<{label: string, type: string}>} columns - Columns
 * @param {Array<Array<*>>} rows - Rows
 * @param {string} [locale] - Locale of the numbers
 * @returns {Blob}
 */
export function csvBlob(columns, rows, locale = 'fr-FR') {
    return new Blob(['\uFEFF' + toCsv(columns, rows, locale)], { type: 'text/csv;charset=utf-8' });
}

/**
 * Text escaped for XML, without the characters XML refuses
 * @param {*} value - Text
 * @returns {string}
 */
function xml(value) {
    return String(value)
        // eslint-disable-next-line no-control-regex
        .replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F\uFFFE\uFFFF]/g, '')
        .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

/**
 * Letters of a column of a sheet: 0 -> A, 26 -> AA
 * @param {number} index - Index of the column, from 0
 * @returns {string}
 */
export function columnLetters(index) {
    let letters = '';
    for (let n = index + 1; n > 0; n = Math.floor((n - 1) / 26)) {
        letters = String.fromCharCode(65 + (n - 1) % 26) + letters;
    }
    return letters;
}

/**
 * Name of an Excel sheet: without the refused characters, 31 characters at most
 * @param {string} name - Wanted name
 * @returns {string}
 */
export function sheetName(name) {
    const clean = String(name || '').replace(SHEET_NAME_FORBIDDEN, ' ').replace(/\s+/g, ' ').replace(/^'+|'+$/g, '').trim();
    return clean.slice(0, SHEET_NAME_MAX) || 'Data';
}

/**
 * Cell of a sheet: a number (amounts with 2 decimals) or an inline text (never a formula)
 * @param {string} ref - Reference of the cell (A1)
 * @param {*} value - Raw value
 * @param {string} type - Type of the column, `header` for the first row
 * @returns {string} Empty for an empty cell
 */
function xlsxCell(ref, value, type) {
    if (type === 'amount' || type === 'number') {
        const number = numberOf(value);
        return number === null ? '' : `<c r="${ref}"${type === 'amount' ? ' s="2"' : ''}><v>${number}</v></c>`;
    }
    if (value === null || value === undefined || value === '') {
        return '';
    }
    return `<c r="${ref}" t="inlineStr"${type === 'header' ? ' s="1"' : ''}><is><t xml:space="preserve">${xml(value)}</t></is></c>`;
}

/**
 * XML of the sheet: the header row in bold and frozen, then the rows
 * @param {Array<{label: string, type: string}>} columns - Columns
 * @param {Array<Array<*>>} rows - Rows
 * @returns {string}
 */
function sheetXml(columns, rows) {
    const row = (cells, r) => `<row r="${r}">${cells.join('')}</row>`;
    const header = row(columns.map((column, i) => xlsxCell(`${columnLetters(i)}1`, column.label, 'header')), 1);
    const body = rows.map((values, r) =>
        row(columns.map((column, i) => xlsxCell(`${columnLetters(i)}${r + 2}`, values[i], column.type)), r + 2));
    const widths = columns.map((column, i) =>
        `<col min="${i + 1}" max="${i + 1}" width="${Math.min(40, Math.max(12, String(column.label).length + 2))}" customWidth="1"/>`);
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        + '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        + '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
        + `<cols>${widths.join('')}</cols>`
        + `<sheetData>${header}${body.join('')}</sheetData>`
        + '</worksheet>';
}

/** Styles of the workbook: 0 = default, 1 = bold (header), 2 = amount "#,##0.00" */
const STYLES_XML = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    + '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
    + '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
    + '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
    + '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
    + '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
    + '<cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
    + '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
    + '<xf numFmtId="4" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>'
    + '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
    + '</styleSheet>';

/**
 * Excel workbook (.xlsx) of a table, a single sheet
 * @param {string} name - Name of the sheet
 * @param {Array<{label: string, type: string}>} columns - Columns
 * @param {Array<Array<*>>} rows - Rows
 * @param {Date} [date] - Date of the entries of the file
 * @returns {Promise<Uint8Array>}
 */
export function toXlsx(name, columns, rows, date = new Date()) {
    const header = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    return createZip([
        {
            name: '[Content_Types].xml',
            data: header + '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                + '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                + '<Default Extension="xml" ContentType="application/xml"/>'
                + '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                + '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                + '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
                + '</Types>'
        },
        {
            name: '_rels/.rels',
            data: header + '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                + '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                + '</Relationships>'
        },
        {
            name: 'xl/workbook.xml',
            data: header + '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                + `<sheets><sheet name="${xml(sheetName(name))}" sheetId="1" r:id="rId1"/></sheets></workbook>`
        },
        {
            name: 'xl/_rels/workbook.xml.rels',
            data: header + '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                + '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                + '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
                + '</Relationships>'
        },
        { name: 'xl/worksheets/sheet1.xml', data: sheetXml(columns, rows) },
        { name: 'xl/styles.xml', data: STYLES_XML }
    ], date);
}

/**
 * Name of an exported file: "carbure-<title>-<from>_<to>.<extension>", without the
 * characters the systems refuse
 * @param {string} title - Title of the table
 * @param {string} period - Period ("2026-01_2026-12"), may be empty
 * @param {string} extension - Extension (csv, xlsx)
 * @returns {string}
 */
export function exportFileName(title, period, extension) {
    const slug = String(title || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '')
        .toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 60) || 'data';
    return `carbure-${slug}${period ? `-${period}` : ''}.${extension}`;
}

/**
 * Saves a file in the downloads of the browser
 * @param {Blob} blob - Content
 * @param {string} name - Name of the file
 */
export function downloadFile(blob, name) {
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = name;
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}
