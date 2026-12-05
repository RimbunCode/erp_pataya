import FinancialStatementPage from "./Components/FinancialStatementPage";

// Arus Kas: aktivitas, rekonsiliasi saldo kas, dan pembanding disusun server (`CashFlowReport`).
export default function CashFlow() {
  return (
    <FinancialStatementPage noteKey="report.finance.cash_flow.basic_version" />
  );
}
