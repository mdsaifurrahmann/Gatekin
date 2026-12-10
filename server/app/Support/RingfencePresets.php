<?php

namespace App\Support;

/**
 * Starting points for common ringfences: document apps and script hosts are
 * the usual first step of a phishing attack.
 */
final class RingfencePresets
{
    public const SCRIPT_HOSTS = [
        'powershell.exe', 'pwsh.exe', 'cmd.exe', 'wscript.exe', 'cscript.exe', 'mshta.exe',
        'rundll32.exe', 'regsvr32.exe', 'certutil.exe', 'bitsadmin.exe', 'msbuild.exe', 'installutil.exe',
        'sh', 'bash', 'zsh', 'dash', 'osascript', 'python*', 'perl', 'ruby', 'curl', 'node',
    ];

    /** @return array<string, array{name: string, description: string, parents: list<string>, children: list<string>}> */
    public static function all(): array
    {
        return [
            'office' => [
                'name' => 'Office apps cannot start scripts',
                'description' => 'Word, Excel, PowerPoint and Outlook cannot launch shells or script hosts, which stops most macro attacks.',
                'parents' => [
                    'winword.exe', 'excel.exe', 'powerpnt.exe', 'outlook.exe', 'onenote.exe', 'mspub.exe', 'msaccess.exe',
                    'Microsoft Word', 'Microsoft Excel', 'Microsoft PowerPoint', 'Microsoft Outlook', 'Microsoft OneNote',
                ],
                'children' => self::SCRIPT_HOSTS,
            ],
            'documents' => [
                'name' => 'PDF readers and mail apps cannot start scripts',
                'description' => 'Acrobat, Preview, Mail and Thunderbird cannot launch shells or script hosts.',
                'parents' => ['acrord32.exe', 'acrobat.exe', 'AdobeAcrobat', 'AdobeReader', 'Preview', 'Mail', 'thunderbird*'],
                'children' => self::SCRIPT_HOSTS,
            ],
            'script-hosts' => [
                'name' => 'Script hosts cannot start downloaded tools',
                'description' => 'Shells and script hosts cannot launch programs from Downloads or temporary folders.',
                'parents' => ['powershell.exe', 'pwsh.exe', 'cmd.exe', 'wscript.exe', 'cscript.exe', 'mshta.exe', 'osascript', 'sh', 'bash', 'zsh'],
                'children' => ['*/downloads/*', '*/appdata/local/temp/*', '/tmp/*', '/private/tmp/*', '/private/var/folders/*', '/users/shared/*'],
            ],
        ];
    }
}
