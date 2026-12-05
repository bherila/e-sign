import { statusLabel } from '@/contracts/model';
import { cn } from '@/lib/utils';

interface ContractStatusBadgeProps {
  status: string;
  className?: string | undefined;
}

/** A contract's status as a word, never as colour alone. */
export default function ContractStatusBadge({ status, className }: ContractStatusBadgeProps) {
  return (
    <span
      className={cn(
        'inline-flex w-fit shrink-0 items-center whitespace-nowrap rounded-full border px-2 py-0.5 text-xs font-medium',
        status === 'active'
          ? 'border-green-300 bg-green-50 text-green-900 dark:border-green-700 dark:bg-green-950 dark:text-green-100'
          : 'border-gray-300 bg-gray-50 text-gray-800 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100',
        className,
      )}
    >
      {statusLabel(status)}
    </span>
  );
}
