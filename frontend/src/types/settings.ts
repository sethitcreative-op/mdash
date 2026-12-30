export interface CompanySettings {
  website_name: string;
  company_name: string;
  address_line1: string;
  address_line2: string;
  address_line3: string;
  city: string;
  state: string;
  zip_code: string;
  country: string;
  phone: string;
  fax: string;
  email: string;
  support_email: string;
  admin_email?: string;
  website: string;
  ein: string;
  sales_tax_number: string;
  incorporation_status: string;
  recycle_bin_retention_days?: number;
  has_custom_logo: boolean;
  logo_version: string;
  logo_url: string;
  formatted_address?: string;
  single_line_address?: string;
  updated_at?: string;
}

export const DEFAULT_COMPANY_SETTINGS: CompanySettings = {
  website_name: 'MDash & OneUp ERP',
  company_name: 'Medical General Products, LLC',
  address_line1: '7211 Austin Street',
  address_line2: '',
  address_line3: '',
  city: 'Forest Hills',
  state: 'New York',
  zip_code: '11375',
  country: 'United States',
  phone: '(888) 803-6975',
  fax: '(917) 512-6124',
  email: '',
  support_email: '',
  admin_email: '',
  website: 'www.mgpwholesale.com',
  ein: '81-2087521',
  sales_tax_number: '',
  incorporation_status: 'None',
  recycle_bin_retention_days: 30,
  has_custom_logo: false,
  logo_version: 'default',
  logo_url: '/pics/mgp-clear.png',
  formatted_address:
    '7211 Austin Street\nForest Hills, NY 11375\nPhone : (888) 803-6975\nFax : (917) 512-6124\nWebsite : www.mgpwholesale.com',
  single_line_address: '7211 Austin Street, Forest Hills, NY 11375',
  updated_at: '',
};
