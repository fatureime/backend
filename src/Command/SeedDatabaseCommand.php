<?php

namespace App\Command;

use App\Entity\Article;
use App\Entity\BankAccount;
use App\Entity\Business;
use App\Entity\Invoice;
use App\Entity\InvoiceItem;
use App\Entity\InvoiceStatus;
use App\Entity\Tax;
use App\Entity\Tenant;
use App\Entity\User;
use App\Repository\ArticleRepository;
use App\Repository\BankAccountRepository;
use App\Repository\BusinessRepository;
use App\Repository\InvoiceItemRepository;
use App\Repository\InvoiceRepository;
use App\Repository\InvoiceStatusRepository;
use App\Repository\TaxRepository;
use App\Repository\TenantRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Faker\Factory;
use Faker\Generator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[AsCommand(
    name: 'app:seed-database',
    description: 'Seed the database with sample data for local development'
)]
class SeedDatabaseCommand extends Command
{
    private Generator $faker;
    private array $taxes = [];
    private array $invoiceStatuses = [];
    private array $tenants = [];
    private array $users = [];
    private array $businesses = [];
    private array $articles = [];
    private array $bankAccounts = [];
    private array $invoices = [];
    private array $invoiceItems = [];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private TenantRepository $tenantRepository,
        private UserRepository $userRepository,
        private BusinessRepository $businessRepository,
        private ArticleRepository $articleRepository,
        private BankAccountRepository $bankAccountRepository,
        private InvoiceRepository $invoiceRepository,
        private InvoiceItemRepository $invoiceItemRepository,
        private TaxRepository $taxRepository,
        private InvoiceStatusRepository $invoiceStatusRepository,
        private UserPasswordHasherInterface $passwordHasher
    ) {
        parent::__construct();
        $this->faker = Factory::create();
    }

    protected function configure(): void
    {
        $this->addOption(
            'force',
            'f',
            InputOption::VALUE_NONE,
            'Skip confirmation prompts'
        );
        $this->addOption(
            'no-clear',
            null,
            InputOption::VALUE_NONE,
            'Do not clear existing data before seeding'
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $force = $input->getOption('force');
        $noClear = $input->getOption('no-clear');

        $io->title('Database Seeder');

        // Check if data exists
        $hasData = $this->checkForExistingData();
        $shouldClear = false;

        if ($noClear) {
            // Skip clearing if --no-clear is specified
            $shouldClear = false;
            if ($hasData) {
                $io->info('Existing data found. Seeding on top of existing data (--no-clear option).');
            }
        } elseif ($hasData) {
            if ($force) {
                $shouldClear = true;
            } else {
                if ($io->confirm('Existing data found. Do you want to clear it before seeding?', false)) {
                    $shouldClear = true;
                } else {
                    $io->info('Seeding on top of existing data.');
                }
            }
        }

        try {
            $this->entityManager->beginTransaction();

            // Clear existing data if needed
            if ($shouldClear) {
                $io->section('Clearing existing data...');
                $this->clearExistingData($io);
            }

            // Seed reference data
            $io->section('Seeding reference data...');
            $this->seedReferenceData($io);

            // Seed tenants
            $io->section('Seeding tenants...');
            $this->seedTenants($io);

            // Seed users
            $io->section('Seeding users...');
            $this->seedUsers($io);

            // Seed businesses
            $io->section('Seeding businesses...');
            $this->seedBusinesses($io);

            // Seed articles
            $io->section('Seeding articles...');
            $this->seedArticles($io);

            // Seed bank accounts
            $io->section('Seeding bank accounts...');
            $this->seedBankAccounts($io);

            // Seed invoices
            $io->section('Seeding invoices...');
            $this->seedInvoices($io);

            // Seed invoice items
            $io->section('Seeding invoice items...');
            $this->seedInvoiceItems($io);

            $this->entityManager->flush();
            $this->entityManager->commit();

            // Display summary
            $io->success('Database seeded successfully!');
            $this->displaySummary($io);

            return Command::SUCCESS;
        } catch (\Exception $e) {
            $this->entityManager->rollback();
            $io->error('Error seeding database: ' . $e->getMessage());
            $io->error($e->getTraceAsString());
            return Command::FAILURE;
        }
    }

    private function checkForExistingData(): bool
    {
        $tenantCount = $this->tenantRepository->count([]);
        return $tenantCount > 0;
    }

    private function clearExistingData(SymfonyStyle $io): void
    {
        // Clear in reverse dependency order
        $io->text('Clearing invoice items...');
        $this->entityManager->createQuery('DELETE FROM App\Entity\InvoiceItem')->execute();

        $io->text('Clearing invoices...');
        $this->entityManager->createQuery('DELETE FROM App\Entity\Invoice')->execute();

        $io->text('Clearing bank accounts...');
        $this->entityManager->createQuery('DELETE FROM App\Entity\BankAccount')->execute();

        $io->text('Clearing articles...');
        $this->entityManager->createQuery('DELETE FROM App\Entity\Article')->execute();

        $io->text('Clearing businesses...');
        $this->entityManager->createQuery('DELETE FROM App\Entity\Business')->execute();

        $io->text('Clearing users...');
        $this->entityManager->createQuery('DELETE FROM App\Entity\User')->execute();

        $io->text('Clearing tenants...');
        $this->entityManager->createQuery('DELETE FROM App\Entity\Tenant')->execute();

        $this->entityManager->flush();
        $io->success('Existing data cleared.');
    }

    private function seedReferenceData(SymfonyStyle $io): void
    {
        // Fetch existing Tax records (seeded in migrations)
        $this->taxes = $this->taxRepository->findAll();
        $io->text(sprintf('Found %d tax rates', count($this->taxes)));

        // Fetch existing InvoiceStatus records (seeded in migrations)
        $this->invoiceStatuses = $this->invoiceStatusRepository->findAllOrderedByCode();
        $io->text(sprintf('Found %d invoice statuses', count($this->invoiceStatuses)));

        if (empty($this->taxes) || empty($this->invoiceStatuses)) {
            throw new \RuntimeException('Tax or InvoiceStatus data not found. Please run migrations first.');
        }
    }

    private function seedTenants(SymfonyStyle $io): void
    {
        $count = $this->faker->numberBetween(3, 5);
        $this->tenants = [];

        for ($i = 0; $i < $count; $i++) {
            $tenant = new Tenant();
            $tenant->setName($this->faker->company() . ' Tenant');
            $tenant->setHasPaid($this->faker->boolean(30)); // 30% chance of having paid
            $tenant->setIsAdmin($i === 0); // First tenant is admin

            $this->entityManager->persist($tenant);
            $this->tenants[] = $tenant;
        }

        $this->entityManager->flush();
        $io->success(sprintf('Created %d tenants', count($this->tenants)));
    }

    private function seedUsers(SymfonyStyle $io): void
    {
        $this->users = [];
        $existingEmails = array_map(fn($u) => $u->getEmail(), $this->userRepository->findAll());

        foreach ($this->tenants as $tenant) {
            $userCount = $this->faker->numberBetween(2, 3);

            for ($i = 0; $i < $userCount; $i++) {
                // Generate unique email
                do {
                    $email = $this->faker->safeEmail();
                } while (in_array($email, $existingEmails));
                $existingEmails[] = $email;

                $user = new User();
                $user->setEmail($email);
                $user->setPassword($this->passwordHasher->hashPassword($user, 'password123'));
                $user->setRoles($i === 0 ? ['ROLE_USER', 'ROLE_ADMIN'] : ['ROLE_USER']);
                $user->setEmailVerified($this->faker->boolean(80)); // 80% verified
                $user->setTenant($tenant);
                $user->setIsActive($this->faker->boolean(90)); // 90% active

                $this->entityManager->persist($user);
                $this->users[] = $user;
            }
        }

        $this->entityManager->flush();
        $io->success(sprintf('Created %d users', count($this->users)));
    }

    private function seedBusinesses(SymfonyStyle $io): void
    {
        $this->businesses = [];

        foreach ($this->tenants as $tenant) {
            $businessCount = $this->faker->numberBetween(2, 4);
            $tenantUsers = array_filter($this->users, fn($u) => $u->getTenant() === $tenant);
            $tenantUsers = array_values($tenantUsers);
            $issuerBusiness = null;

            for ($i = 0; $i < $businessCount; $i++) {
                $business = new Business();
                $business->setBusinessName($this->faker->company());
                $business->setTradeName($this->faker->optional(0.7)->company());
                $business->setBusinessType($this->faker->optional(0.6)->randomElement(['LLC', 'Corporation', 'Partnership', 'Sole Proprietorship']));
                $business->setUniqueIdentifierNumber($this->faker->optional(0.8)->numerify('##########'));
                $business->setBusinessNumber($this->faker->optional(0.7)->numerify('BN-#######'));
                $business->setFiscalNumber($this->faker->optional(0.8)->numerify('FN-#######'));
                $business->setNumberOfEmployees($this->faker->optional(0.7)->numberBetween(1, 500));
                $registrationDate = $this->faker->optional(0.6)->dateTimeBetween('-10 years', 'now');
                if ($registrationDate) {
                    $business->setRegistrationDate(\DateTimeImmutable::createFromMutable($registrationDate)->setTime(0, 0));
                }
                $business->setMunicipality($this->faker->optional(0.8)->city());
                $business->setAddress($this->faker->optional(0.9)->address());
                $business->setPhone($this->faker->optional(0.8)->phoneNumber());
                $business->setEmail($this->faker->optional(0.9)->companyEmail());
                $business->setCapital($this->faker->optional(0.5)->randomFloat(2, 1000, 1000000));
                $business->setArbkStatus($this->faker->optional(0.4)->randomElement(['Active', 'Inactive', 'Pending']));
                $business->setVatNumber($this->faker->optional(0.7)->numerify('VAT-#######'));
                $business->setCreatedBy($tenantUsers[0] ?? $this->users[0]);
                $business->setTenant($tenant);

                $this->entityManager->persist($business);
                $this->businesses[] = $business;

                // First business becomes issuer business
                if ($i === 0) {
                    $issuerBusiness = $business;
                }
            }

            // Set issuer business for tenant
            if ($issuerBusiness) {
                $tenant->setIssuerBusiness($issuerBusiness);
            }
        }

        $this->entityManager->flush();
        $io->success(sprintf('Created %d businesses', count($this->businesses)));
    }

    private function seedArticles(SymfonyStyle $io): void
    {
        $this->articles = [];
        $units = ['pcs', 'hours', 'kg', 'g', 'm', 'cm', 'L', 'mL', 'box', 'pack'];

        foreach ($this->businesses as $business) {
            $articleCount = $this->faker->numberBetween(5, 10);

            for ($i = 0; $i < $articleCount; $i++) {
                $article = new Article();
                $article->setBusiness($business);
                $article->setName($this->faker->words(3, true) . ' Product');
                $article->setDescription($this->faker->optional(0.7)->sentence(10));
                $article->setUnitPrice($this->faker->randomFloat(2, 1, 1000));
                $article->setUnit($this->faker->optional(0.8)->randomElement($units));

                $this->entityManager->persist($article);
                $this->articles[] = $article;
            }
        }

        $this->entityManager->flush();
        $io->success(sprintf('Created %d articles', count($this->articles)));
    }

    private function seedBankAccounts(SymfonyStyle $io): void
    {
        $this->bankAccounts = [];

        foreach ($this->businesses as $business) {
            $accountCount = $this->faker->numberBetween(1, 2);

            for ($i = 0; $i < $accountCount; $i++) {
                $bankAccount = new BankAccount();
                $bankAccount->setBusiness($business);
                $bankAccount->setIban($this->faker->optional(0.8)->iban());
                $bankAccount->setSwift($this->faker->optional(0.7)->swiftBicNumber());
                $bankAccount->setBankAccountNumber($this->faker->numerify('####-####-####-####'));
                $bankAccount->setBankName($this->faker->optional(0.9)->company() . ' Bank');

                $this->entityManager->persist($bankAccount);
                $this->bankAccounts[] = $bankAccount;
            }
        }

        $this->entityManager->flush();
        $io->success(sprintf('Created %d bank accounts', count($this->bankAccounts)));
    }

    private function seedInvoices(SymfonyStyle $io): void
    {
        $this->invoices = [];

        foreach ($this->tenants as $tenant) {
            $invoiceCount = $this->faker->numberBetween(5, 15);
            $tenantBusinesses = array_filter($this->businesses, fn($b) => $b->getTenant() === $tenant);
            $tenantBusinesses = array_values($tenantBusinesses);

            if (empty($tenantBusinesses)) {
                continue;
            }

            $issuerBusiness = $tenant->getIssuerBusiness();
            if (!$issuerBusiness) {
                $issuerBusiness = $tenantBusinesses[0];
            }

            // Get existing invoice numbers for this issuer to avoid duplicates
            $existingInvoices = $this->invoiceRepository->findByIssuerBusiness($issuerBusiness);
            $existingInvoiceNumbers = array_map(fn($inv) => $inv->getInvoiceNumber(), $existingInvoices);

            for ($i = 0; $i < $invoiceCount; $i++) {
                // Generate unique invoice number per issuer
                do {
                    $invoiceNumber = $this->faker->numerify('INV-####-####');
                } while (in_array($invoiceNumber, $existingInvoiceNumbers));
                $existingInvoiceNumbers[] = $invoiceNumber;

                $invoice = new Invoice();
                $invoice->setIssuer($issuerBusiness);
                $invoice->setReceiver($this->faker->randomElement($tenantBusinesses));
                $invoice->setInvoiceNumber($invoiceNumber);
                $invoiceDate = $this->faker->dateTimeBetween('-1 year', '+1 month');
                $invoice->setInvoiceDate(\DateTimeImmutable::createFromMutable($invoiceDate)->setTime(0, 0));
                
                $dueDate = $this->faker->dateTimeBetween('now', '+3 months');
                $invoice->setDueDate(\DateTimeImmutable::createFromMutable($dueDate)->setTime(0, 0));
                $invoice->setStatus($this->faker->randomElement($this->invoiceStatuses));
                $invoice->setSubtotal('0.00');
                $invoice->setTotal('0.00');

                $this->entityManager->persist($invoice);
                $this->invoices[] = $invoice;
            }
        }

        $this->entityManager->flush();
        $io->success(sprintf('Created %d invoices', count($this->invoices)));
    }

    private function seedInvoiceItems(SymfonyStyle $io): void
    {
        $this->invoiceItems = [];

        foreach ($this->invoices as $invoice) {
            $itemCount = $this->faker->numberBetween(2, 5);
            $issuerBusiness = $invoice->getIssuer();
            $issuerArticles = array_filter($this->articles, fn($a) => $a->getBusiness() === $issuerBusiness);
            $issuerArticles = array_values($issuerArticles);

            for ($i = 0; $i < $itemCount; $i++) {
                $item = new InvoiceItem();
                $item->setInvoice($invoice);
                
                // 70% chance to link to an article, 30% standalone
                if (!empty($issuerArticles) && $this->faker->boolean(70)) {
                    $item->setArticle($this->faker->randomElement($issuerArticles));
                    $item->setDescription($item->getArticle()->getName());
                    $item->setUnitPrice($item->getArticle()->getUnitPrice());
                } else {
                    $item->setDescription($this->faker->sentence(4));
                    $item->setUnitPrice($this->faker->randomFloat(2, 1, 500));
                }

                $item->setQuantity($this->faker->randomFloat(2, 0.5, 100));
                $item->setTax($this->faker->randomElement($this->taxes));
                $item->setSortOrder($i);

                // Calculate totals (will be recalculated by entity lifecycle, but set initial values)
                $item->calculateTotals();

                $this->entityManager->persist($item);
                $this->invoiceItems[] = $item;
            }

            // Recalculate invoice totals after all items are added
            $invoice->calculateTotals();
        }

        $this->entityManager->flush();
        $io->success(sprintf('Created %d invoice items', count($this->invoiceItems)));
    }

    private function displaySummary(SymfonyStyle $io): void
    {
        $io->section('Summary');
        $io->table(
            ['Entity', 'Count'],
            [
                ['Tenants', count($this->tenants)],
                ['Users', count($this->users)],
                ['Businesses', count($this->businesses)],
                ['Articles', count($this->articles)],
                ['Bank Accounts', count($this->bankAccounts)],
                ['Invoices', count($this->invoices)],
                ['Invoice Items', count($this->invoiceItems)],
            ]
        );
    }
}
