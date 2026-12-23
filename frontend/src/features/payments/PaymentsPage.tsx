import React from 'react';
import { PaymentSecurityGate } from './PaymentSecurityGate';
import { CreditCardsVaultWorkspace } from './CreditCardsVaultWorkspace';

export const PaymentsPage: React.FC = () => (
  <PaymentSecurityGate>
    {({ lockVault, openChangeCode }) => (
      <CreditCardsVaultWorkspace lockVault={lockVault} openChangeCode={openChangeCode} />
    )}
  </PaymentSecurityGate>
);
