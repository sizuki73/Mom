<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        @page { size: A4; margin: 28pt; }

        body {
            font-family: 'IBM Plex Sans', sans-serif;
            font-size: 10pt;
            line-height: 1.65;
            color: #1E2A24;
        }

        h1, h2, h3 {
            font-family: 'Source Serif 4', Georgia, serif;
            color: #163A31;
            line-height: 1.3;
        }
        h1 {
            font-size: 19pt;
            border-bottom: 2px solid #1F4B3F;
            padding-bottom: 8px;
            margin: 0 0 16pt;
        }
        h2 {
            font-size: 15pt;
            border-top: 1px solid #DAD5C6;
            padding-top: 10pt;
            margin: 18pt 0 8pt;
        }
        h3 {
            font-size: 12.5pt;
            color: #1E2A24;
            margin: 12pt 0 6pt;
        }

        p { margin: 0 0 8pt; }
        strong { color: #1E2A24; font-weight: 600; }
        a { color: #1F4B3F; text-decoration: none; }

        ul, ol { margin: 0 0 8pt; padding-left: 18pt; }
        li { margin-bottom: 3pt; }

        hr {
            border: none;
            border-top: 1px solid #DAD5C6;
            margin: 14pt 0;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin: 4pt 0 14pt;
            font-size: 9pt;
        }
        th {
            background: #E7EEE9;
            color: #163A31;
            font-weight: 600;
            text-align: left;
            padding: 5pt 6pt;
            border: 1px solid #DAD5C6;
        }
        td {
            padding: 5pt 6pt;
            border: 1px solid #DAD5C6;
            vertical-align: top;
        }

        blockquote {
            border-left: 3px solid #A9873F;
            margin: 0 0 10pt;
            padding: 2pt 0 2pt 10pt;
            color: #57645C;
        }

        code {
            font-family: Consolas, 'IBM Plex Mono', monospace;
            background: #E7EEE9;
            padding: 0 3pt;
            font-size: 0.9em;
        }
        pre {
            background: #F5F4EF;
            border: 1px solid #DAD5C6;
            padding: 8pt;
            font-family: Consolas, 'IBM Plex Mono', monospace;
            font-size: 8.5pt;
            white-space: pre-wrap;
        }

        .task-list-item { list-style: none; margin-left: -14pt; }
    </style>
</head>
<body>
{!! $html !!}
</body>
</html>
