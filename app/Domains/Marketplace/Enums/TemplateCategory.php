<?php

declare(strict_types=1);

namespace App\Domains\Marketplace\Enums;

/** Marketplace categories (spec §11). */
enum TemplateCategory: string
{
    case Cms = 'cms';
    case Erp = 'erp';
    case Crm = 'crm';
    case Helpdesk = 'helpdesk';
    case Ecommerce = 'ecommerce';
    case Analytics = 'analytics';
    case Automation = 'automation';
    case DevTools = 'dev_tools';

    public function label(): string
    {
        return match ($this) {
            self::Cms => 'CMS',
            self::Erp => 'ERP',
            self::Crm => 'CRM',
            self::Helpdesk => 'Helpdesk',
            self::Ecommerce => 'Ecommerce',
            self::Analytics => 'Analytics',
            self::Automation => 'Automation',
            self::DevTools => 'Dev tools',
        };
    }
}
