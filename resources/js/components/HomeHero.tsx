import MainTitle from '@/components/MainTitle';

interface HomeHeroProps {
  /** The deployment's name, `config('app.name')` (APP_NAME), read from the mount point. */
  appName: string;
}

/**
 * The public landing heading. The name is the deployment's own, never a product label compiled
 * into the bundle, so one build serves every installation under the name it was given.
 */
export default function HomeHero({ appName }: HomeHeroProps) {
  return (
    <div className="mb-8">
      <MainTitle>{appName}</MainTitle>
      <p className="text-muted-foreground mt-2 max-w-2xl">
        Prepare PDF agreements, collect each signer&apos;s electronic signature, and keep the sealed,
        executed copy.
      </p>
    </div>
  );
}
