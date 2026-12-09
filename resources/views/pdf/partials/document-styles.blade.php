    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        html {
            margin: 30px 0;
        }

        body {
            font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif;
            font-size: 13px;
            color: #1a1a1a;
            line-height: 1.5;
        }

        .invoice-container {
            padding: 10px 50px;
        }

        /* Header */
        .header {
            display: table;
            width: 100%;
            margin-bottom: 40px;
        }

        .header-left {
            display: table-cell;
            width: 50%;
            vertical-align: top;
        }

        .header-right {
            display: table-cell;
            width: 50%;
            vertical-align: top;
            text-align: right;
        }

        .org-name {
            font-size: 22px;
            font-weight: 700;
            color: #111827;
            margin-bottom: 4px;
        }

        .invoice-title {
            font-size: 28px;
            font-weight: 700;
            color: #111827;
            letter-spacing: -0.5px;
        }

        .invoice-number {
            font-size: 14px;
            color: #6b7280;
            margin-top: 4px;
        }

        /* Status badge */
        .status-badge {
            display: inline-block;
            padding: 3px 12px;
            border-radius: 9999px;
            font-size: 11px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-top: 8px;
        }

        .status-draft { background: #f3f4f6; color: #4b5563; }
        .status-sent { background: #dbeafe; color: #1d4ed8; }
        .status-paid { background: #dcfce7; color: #15803d; }
        .status-partial { background: #fef3c7; color: #a16207; }
        .status-overdue { background: #fee2e2; color: #b91c1c; }
        .status-cancelled { background: #f3f4f6; color: #6b7280; }
        .status-accepted { background: #dcfce7; color: #15803d; }
        .status-declined { background: #fee2e2; color: #b91c1c; }
        .status-expired { background: #f3f4f6; color: #6b7280; }

        /* Info sections */
        .info-row {
            display: table;
            width: 100%;
            margin-bottom: 32px;
        }

        .info-col {
            display: table-cell;
            width: 50%;
            vertical-align: top;
        }

        .info-label {
            font-size: 10px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.8px;
            color: #9ca3af;
            margin-bottom: 6px;
        }

        .info-value {
            font-size: 13px;
            color: #374151;
        }

        .info-value strong {
            color: #111827;
        }

        /* Dates row */
        .dates-row {
            display: table;
            width: 100%;
            margin-bottom: 32px;
            padding: 16px 20px;
            background: #f9fafb;
            border-radius: 6px;
        }

        .date-col {
            display: table-cell;
            width: 33.33%;
            vertical-align: top;
        }

        /* Amount table */
        .amount-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 32px;
        }

        .amount-table thead th {
            font-size: 10px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.8px;
            color: #9ca3af;
            padding: 10px 16px;
            border-bottom: 2px solid #e5e7eb;
            text-align: left;
        }

        .amount-table thead th:last-child {
            text-align: right;
        }

        .amount-table tbody td {
            padding: 14px 16px;
            border-bottom: 1px solid #f3f4f6;
            color: #374151;
        }

        .amount-table tbody td:last-child {
            text-align: right;
        }

        .amount-table .num {
            text-align: right;
            white-space: nowrap;
        }

        .amount-table .line-description {
            overflow-wrap: anywhere;
        }

        .amount-table tfoot td {
            padding: 14px 16px;
            font-weight: 700;
            border-top: 2px solid #111827;
        }

        .amount-table tfoot td:last-child {
            text-align: right;
            font-size: 18px;
            color: #111827;
        }

        /* Notes */
        .notes-section {
            margin-top: 20px;
            padding: 16px 20px;
            background: #f9fafb;
            border-radius: 6px;
        }

        .notes-section .info-label {
            margin-bottom: 8px;
        }

        .notes-text {
            font-size: 12px;
            color: #6b7280;
            white-space: pre-line;
        }

        .tax-exempt-note {
            margin-top: 12px;
            font-size: 12px;
            color: #374151;
            white-space: pre-line;
        }

        .org-logo {
            max-height: 60px;
            max-width: 220px;
            margin-bottom: 8px;
        }

        .seller-details {
            font-size: 12px;
            color: #374151;
        }

        .bank-section {
            margin-top: 16px;
        }

        /* Footer */
        .footer {
            margin-top: 48px;
            padding-top: 16px;
            border-top: 1px solid #e5e7eb;
            text-align: center;
            font-size: 11px;
            color: #9ca3af;
        }

        .footer-text {
            white-space: pre-line;
            margin-bottom: 6px;
            color: #6b7280;
        }
    </style>
