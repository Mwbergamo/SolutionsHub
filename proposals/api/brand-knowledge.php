<?php
declare(strict_types=1);

/**
 * proposals/api/brand-knowledge.php
 *
 * What the proposal writer may say about CodeBlue itself, and how it should
 * sound. Everything here is approved copy: the model is told to use these
 * facts and never invent others (certifications, years in business, staff
 * counts, guarantees, response times).
 *
 * The PeopleFirst program wording is the same copy the Solutions Creator
 * Check Out proposal uses (app.js, memberBulletTextsC / coverageGroupsRawC),
 * so both tools describe the program the same way. Update it there and here
 * together.
 *
 * The VOICE block is where the brand guidelines' tone-of-voice rules live
 * (see proposals/brand.js for the visual rules). Edit freely; it's read on
 * every generation.
 */

function proposals_brand_voice(): string
{
    return <<<'TXT'
- Write as CodeBlue Technology ("we", "our team"), addressing the customer directly ("you", "your team").
- Plain, confident, consultative English. Short sentences. No hype words ("revolutionary", "cutting-edge", "best-in-class", "synergy"), no exclamation marks, no emoji.
- Lead with the customer's business outcome, then the technology. Every product earns its place with a one-sentence value statement tied to this customer.
- Be specific to the customer's situation in the sources; never pad with generic filler.
- Say "CodeBlue" or "CodeBlue Technology" (never "Code Blue", "CBT" or "Codeblue").
- Product and program names keep their official capitalization: PeopleFirst, Microsoft 365, ConnectWise.
TXT;
}

function proposals_company_facts(): array
{
    return [
        'CodeBlue Technology is a technology solutions provider serving businesses across five service areas: IT Services, Data Center Services, Premise Security, Data Cabling, and Voice over IP.',
        'CodeBlue is an authorized reseller of all major PC and equipment brands, handles procurement at competitive pricing, and preps hardware before it arrives on site.',
        'Customers reach CodeBlue support by phone at (804) 521-7660 or by email at Service@codebluetechnology.com; both create a tracked case with status updates until resolution.',
        'Customers get a live help desk and a customer portal for tracking tickets, invoices and agreements.',
        'A proposal, together with CodeBlue\'s Master Services Agreement and applicable Service Attachments (available at codebluetechnology.com/legal), forms the full agreement once accepted.',
        'CodeBlue offers walk-in counter support at its office.',
    ];
}

/** PeopleFirst: CodeBlue's managed IT membership program (approved copy). */
function proposals_program_peoplefirst(): array
{
    return [
        'name' => 'PeopleFirst',
        'summary' => "CodeBlue's PeopleFirst support program takes care of your team, no matter the nature of the issue. Technology touches most of the workday, and this program lends support to the issues that affect production the most, with maintenance, support and service across every area of the business. It is priced per member (per covered person) per month.",
        'member_benefits' => [
            'Hardware and software support with on-going maintenance.',
            'Hardware and software security with managed oversight and remediation from CodeBlue.',
            'Quarterly risk and remediation reporting and evaluation.',
            'Bi-annual budget planning for aging assets.',
            'License review and subscription maintenance.',
            'Device coverage of all listed users (PC, Server, Cell Phone, Tablet).',
            '3rd-party vendor support (printers, security cameras, internet, phones).',
            'After-hours support and on-call service.',
            'A dedicated account manager with a full support team behind them.',
            'Walk-in counter support for all covered members at the CodeBlue office.',
            'Priority support for all covered members.',
            'On-site and remote support for all networking-related issues, including switches, firewalling, wireless, and wired.',
            'On-site and remote support for printing and scanning.',
            'On-site and remote support for server(s) and connected data.',
            'On-site and remote support for the voice system and connected devices.',
        ],
        'travel_note' => 'Travel: either travel coverage for all on-site visits at no additional charge, or a one-way trip charge per on-site visit based on distance from the nearest CodeBlue office (remote support always fully covered). Only state which one applies if the sources say so.',
        'coverage' => [
            'Workstations' => 'daily manufacturer-approved patching in a maintenance window; a remote support agent so every user can file and schedule support; next-gen anti-virus that helps prevent infections and supports ransomware remediation; image-based workstation backup retained 30 days unless otherwise stated.',
            'Servers' => 'daily patching in a maintenance window; remote support agent; next-gen anti-virus; image-based server backup retained 30 days unless otherwise stated.',
            'Networking' => 'monitoring and manufacturer-recommended maintenance and updates for the firewall, switching and wireless access, with annual security-update and upgrade options.',
            'Networked Data' => 'support for networked storage, plus daily, weekly and monthly server maintenance (Microsoft patching, OS updates, disk, memory and CPU health).',
            'Peripheral Support' => 'printing, scanning and faxing support; native and third-party voice; security camera health and updates.',
            'Application Support' => 'end-user support for every Microsoft 365 product, Microsoft 365 tenant backup with job verification, and licensing with renewal oversight and co-termination.',
            'Hardware Solutions' => 'computer procurement and setup; Provided Firewalling (firewall hardware, annual maintenance and upgrades delivered as a monthly service).',
            'Vendor Support' => 'CodeBlue opens and works cases with the internet provider, voice provider and print vendor on the customer\'s behalf.',
        ],
        'optional_add_ons' => [
            'Premise Security support', 'Corporate-provided cell phone support', 'Dedicated desktop backup', 'Microsoft 365 backup protection',
            'Server data backup and replication to geo-diverse data centers', 'Multi-factor authentication (Cisco Duo)', 'Microsoft 365 moves and changes support',
        ],
    ];
}
