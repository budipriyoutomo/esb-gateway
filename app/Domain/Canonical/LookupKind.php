<?php

namespace App\Domain\Canonical;

/**
 * The reference lists a picker can search ([ESB-019]); the last three are
 * ESB OMS lists ([ESB-047], [ESB-013]). The values are the
 * route segment of GET /lookups/{kind}.
 */
enum LookupKind: string
{
    case Branches = 'branches';
    case Suppliers = 'suppliers';
    case Locations = 'locations';
    case CoaAccounts = 'coa-accounts';
    case CashBankAccounts = 'cash-bank-accounts';
    case Statuses = 'statuses';
    case TransferProducts = 'transfer-products';
    case Metrics = 'metrics';
    case CategoryTypes = 'category-types';
    case Taxes = 'taxes';
    case ProductCategories = 'product-categories';
    case ProductSubCategories = 'product-sub-categories';
    case Units = 'units';
    case Currencies = 'currencies';
    case ProductDetails = 'product-details';

    /** The products a customer price may be set for ([ESB-070]). */
    case CustomerPricelistProducts = 'customer-pricelist-products';
    case Purposes = 'purposes';
    case BillsOfMaterial = 'bills-of-material';

    /**
     * ESB Core menus ([ESB-012]). Not used by the closing item mappings: their
     * menuID goes to the FnB backend sales push, so they pick PosMenus.
     */
    case Menus = 'menus';

    /** For simple sales ([ESB-060]). Customer branches belong to one customer. */
    case Customers = 'customers';
    case CustomerBranches = 'customer-branches';
    case SalesRepresentatives = 'sales-representatives';

    /** For the customer form ([ESB-074]). */
    case CustomerCategories = 'customer-categories';

    /**
     * ESB OMS (fnb_backend), for promotions ([ESB-050]) and, PosMenus, for
     * the closing item mappings (ADR-032): paged by the ESB. The categories
     * are searched per page, PosMenus in the whole list (ADR-044).
     */
    case MenuCategories = 'menu-categories';
    case MenuCategoryDetails = 'menu-category-details';
    case PosMenus = 'pos-menus';

    /**
     * Whether the list belongs to one branch and cannot be asked for without it.
     */
    public function requiresBranch(): bool
    {
        return $this === self::TransferProducts;
    }

    /**
     * Whether the list belongs to one customer and cannot be asked for
     * without it.
     */
    public function requiresCustomer(): bool
    {
        return $this === self::CustomerBranches;
    }

    /**
     * Whether a branch, when given, narrows the list.
     */
    public function acceptsBranch(): bool
    {
        return in_array($this, [self::Locations, self::CashBankAccounts, self::TransferProducts], true);
    }
}
