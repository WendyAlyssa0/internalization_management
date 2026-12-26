<?php
/**
 * Terms of Service and Privacy Policy (public/legal.php).
 *
 * TO USE THE OFFICIAL TEXT: replace the words below, then change LEGAL_IS_DRAFT to false.
 * The yellow "Draft" note then goes away and the date below shows instead.
 *
 * Each part is: 'Heading' => [lines]. A line that starts with "- " becomes a bullet.
 * Words inside [square brackets] show in yellow: the office must fill them in.
 */
const LEGAL_IS_DRAFT = true;
const LEGAL_UPDATED  = '';   // date the official text starts, for example 'January 15, 2027'

function legal_texts(): array
{
    return [
        'terms' => [
            'title' => 'Terms of Service',
            'intro' => 'The rules for using the PSU Internationalization website and portal.',
            'parts' => [
                'Who can use this website' => [
                    'Anyone can read the public pages. You need an account to apply for a program.',
                    'Accounts are for students, faculty and non-teaching staff of Pangasinan State University, and for visiting participants accepted by the office.',
                ],
                'Your account' => [
                    '- Give true and complete information.',
                    '- Use one account only, and keep your password to yourself.',
                    '- Tell the office right away if you think someone else used your account.',
                ],
                'Your application' => [
                    '- Upload only documents that are yours and are real.',
                    '- Sending an application does not mean you are accepted. The office reviews every application.',
                    '- The office may ask for more documents or correct information.',
                    '- [The office must say here what happens when someone gives false information.]',
                ],
                'What is not allowed' => [
                    '- Using another person\'s name, account or documents.',
                    '- Trying to open pages or records that are not yours.',
                    '- Uploading harmful files, or doing anything that stops the website from working.',
                ],
                'Changes' => [
                    'Programs, requirements and dates may change. Check the announcements for updates.',
                    'The office may update these terms. The newest version is always on this page.',
                ],
            ],
        ],
        'privacy' => [
            'title' => 'Privacy Policy',
            'intro' => 'What information we ask for, why we need it, and your rights.',
            'parts' => [
                'What we ask for' => [
                    '- Your name, sex and date of birth',
                    '- Your PSU ID number, campus, program or office, and position or year level',
                    '- Your email address and other contact details in your profile',
                    '- Your applications, travel details and the documents you upload',
                ],
                'Why we need it' => [
                    '- To create your account and check that you belong to PSU',
                    '- To review your application and check your requirements',
                    '- To help with your travel and keep in touch while you are in a program',
                    '- To make reports for the University',
                ],
                'Who can see it' => [
                    '- You, and the authorized staff of the Internationalization Office',
                    '- [The office must list here who else receives it, for example the partner university you apply to.]',
                ],
                'How long we keep it' => [
                    '[The office must say here how long accounts, applications and documents are kept, and how they are deleted.]',
                ],
                'Your rights' => [
                    'Under the Data Privacy Act of 2012 (Republic Act No. 10173), you may:',
                    '- ask what personal information we have about you',
                    '- ask us to correct it',
                    '- object to how we use it, or ask us to block or remove it when the law allows',
                    '- complain to the National Privacy Commission',
                ],
                'Data Protection Officer' => [
                    '[Name, email and phone number of the PSU Data Protection Officer]',
                ],
            ],
        ],
    ];
}
