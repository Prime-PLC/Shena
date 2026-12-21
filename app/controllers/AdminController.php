<?php
/**
 * Admin Controller - Handles administrative functions
 */
require_once __DIR__ . '/../services/ReportService.php';
require_once __DIR__ . '/../services/PaymentReconciliationService.php';
require_once __DIR__ . '/../services/PaymentStatusService.php';
require_once __DIR__ . '/../services/InAppNotificationService.php';
require_once __DIR__ . '/../services/SmsService.php';
require_once __DIR__ . '/../helpers/ReportDocumentTemplate.php';
require_once __DIR__ . '/../models/PlatinumCoverage.php';
require_once __DIR__ . '/../services/PlatinumPricingService.php';
require_once __DIR__ . '/../services/AccountChangeNotificationService.php';

class AdminController extends BaseController
{
    private $memberModel;
    private $paymentModel;
    private $claimModel;
    private $userModel;
    private $agentModel;
    private $payoutRequestModel;
    private $corporateMemberModel;
    private $beneficiaryModel;
    private $paymentStatusService;

    public function __construct()
    {
        parent::__construct();
        $this->userModel = new User();
        $this->memberModel = null;
        $this->paymentModel = null;
        $this->claimModel = null;
        $this->agentModel = null;
        $this->payoutRequestModel = null;
        $this->corporateMemberModel = null;
        $this->beneficiaryModel = null;
        $this->paymentStatusService = null;
    }

    private function initAdminModels()
    {
        if ($this->memberModel === null) {
            $this->memberModel = new Member();
        }
        if ($this->paymentModel === null) {
            $this->paymentModel = new Payment();
        }
        if ($this->claimModel === null) {
            $this->claimModel = new Claim();
        }
        if ($this->agentModel === null) {
            $this->agentModel = new Agent();
        }
        if ($this->payoutRequestModel === null) {
            $this->payoutRequestModel = new PayoutRequest();
        }
        if ($this->corporateMemberModel === null) {
            $this->corporateMemberModel = new MemberCorporateMember();
        }
        if ($this->beneficiaryModel === null) {
            $this->beneficiaryModel = new Beneficiary();
        }
        if ($this->paymentStatusService === null) {
            $this->paymentStatusService = new PaymentStatusService();
        }
    }


    private function requireAdminAccess()
    {
        if (!isset($_SESSION['user_id']) || !isset($_SESSION['user_role']) ||
            !in_array($_SESSION['user_role'], ['super_admin', 'manager'])) {
            header('Location: /admin-login');
            exit();
        }

        $this->initAdminModels();
    }

    private function friendlyErrorMessage(Throwable $e, string $fallback): string
    {
        error_log($fallback . ': ' . $e->getMessage());
        return $fallback . ' Please review the information and try again.';
    }

    private function parseCorporateMembersFromPost(): array
    {
        global $membership_packages;

        $rows = $_POST['corporate_members'] ?? [];
        if (!is_array($rows)) {
            return [];
        }

        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $packageKey = $this->sanitizeInput($row['package_key'] ?? '');
            $label = $this->sanitizeInput($row['label'] ?? '');
            $relationship = $this->sanitizeInput($row['relationship'] ?? 'corporate');
            $dateOfBirth = $this->sanitizeInput($row['date_of_birth'] ?? '');

            if ($packageKey === '' && $label === '') {
                continue;
            }

            if (!isset($membership_packages[$packageKey])) {
                throw new Exception('Invalid corporate member package selected.');
            }

            $items[] = [
                'id' => max(0, (int)($row['id'] ?? 0)),
                'label' => $label !== '' ? $label : 'Corporate member',
                'relationship' => $relationship !== '' ? $relationship : 'corporate',
                'package_key' => $packageKey,
                'date_of_birth' => $dateOfBirth,
            ];
        }

        return $items;
    }

    private function calculateAccountMonthlyContribution(string $packageKey, array $corporateMembers): array
    {
        global $membership_packages;

        return MembershipPricingService::calculateAccountMonthlyContribution(
            $packageKey,
            $corporateMembers,
            $membership_packages ?? []
        );
    }

    /**
     * Keep active and pending Platinum prices aligned with a deliberately changed package
     * for the principal or corporate member. This does not restart maturity.
     */
    private function refreshActivePlatinumPrices(int $memberId, array $member): void
    {
        $pricing = new PlatinumPricingService();
        $coverages = $this->db->fetchAll(
            "SELECT * FROM platinum_coverages WHERE member_id = :member_id AND status IN ('active', 'pending_payment', 'pending_approval')",
            ['member_id' => $memberId]
        );

        foreach ($coverages as $coverage) {
            $type = $coverage['covered_person_type'] ?? 'principal';
            $packageKey = PlatinumPricingService::resolvePackageKey($member);
            $dateOfBirth = $member['date_of_birth'] ?? null;

            if ($type === 'corporate_member') {
                $corporate = $this->corporateMemberModel->find((int)($coverage['covered_person_id'] ?? 0));
                if (!$corporate || (int)($corporate['member_id'] ?? 0) !== $memberId) {
                    continue;
                }
                $packageKey = (string)($corporate['package_key'] ?? '');
                $dateOfBirth = $corporate['date_of_birth'] ?? null;
            }

            // Contact-only edits must not repair historical rates. Reprice only a changed assignment.
            if (PlatinumPricingService::canonicalPackageKey((string)($coverage['package_key'] ?? '')) === $packageKey) continue;
            $quote = $pricing->quote($packageKey, $dateOfBirth);
            if (!$quote) {
                throw new Exception('An active Platinum group needs a valid package and date of birth before its contribution can be recalculated.');
            }

            $this->db->update('platinum_coverages', [
                'monthly_contribution' => (float)$quote['amount'],
                'package_key' => $quote['package_key'],
                'package_name' => $quote['package_name'],
            ], 'id = :id', ['id' => (int)$coverage['id']]);
        }
    }

    private function enrichMembersForManagement(array $members): array
    {
        $platinumByMember = (new PlatinumCoverage())->accountSummariesByMember();
        foreach ($members as &$member) {
            $member['package_key'] = PlatinumPricingService::canonicalPackageKey((string)($member['package_key'] ?? ''));
            $memberId = (int)($member['id'] ?? 0);
            if ($memberId <= 0) {
                continue;
            }

            $member['corporate_members'] = $this->corporateMemberModel->getActiveForMember($memberId) ?: [];
            $member['beneficiaries'] = $this->beneficiaryModel->getActiveBeneficiaries($memberId) ?: [];
            $member['coverage_summary'] = $this->memberModel->getPlanCoverageSummary($member);
            $member['dependant_relationship_options'] = $this->relationshipOptionsForMember($member, $member['beneficiaries']);
            $member['platinum_groups'] = $platinumByMember[$memberId] ?? [];
        }
        unset($member);

        return $members;
    }

    private function relationshipOptionsForMember(array $member, array $beneficiaries): array
    {
        $coverage = $this->memberModel->getPlanCoverageSummary($member);
        $limits = $coverage['limits'] ?? [];
        $counts = [
            'spouse' => 0,
            'child' => 0,
            'parent' => 0,
            'father_in_law' => 0,
            'mother_in_law' => 0,
        ];

        foreach ($beneficiaries as $beneficiary) {
            $relationship = $this->memberModel->normalizeDependentRelationship((string)($beneficiary['relationship'] ?? ''));
            if (isset($counts[$relationship])) {
                $counts[$relationship]++;
            }
        }

        $options = [];
        if (($limits['spouse'] ?? 0) > $counts['spouse']) {
            $options[] = ['value' => 'spouse', 'label' => 'Spouse'];
        }
        if (($limits['children'] ?? 0) > $counts['child']) {
            $options[] = ['value' => 'child', 'label' => 'Child'];
        }
        if (($limits['parents'] ?? 0) > $counts['parent']) {
            $options[] = ['value' => 'parent', 'label' => 'Parent'];
        }
        $inlawLimit = (int)($limits['inlaws'] ?? 0);
        $inlawCount = $counts['father_in_law'] + $counts['mother_in_law'];
        if ($inlawLimit > $inlawCount) {
            $options[] = ['value' => 'father_in_law', 'label' => 'Father-in-law'];
            $options[] = ['value' => 'mother_in_law', 'label' => 'Mother-in-law'];
        }

        return $options;
    }

    private function getMemberActivationRestrictions(array $member, Payment $paymentModel): array
    {
        $memberId = (int)($member['id'] ?? 0);
        if ($memberId <= 0) {
            return ['Member record is missing a valid ID.'];
        }

        $restrictions = [];
        if (!$paymentModel->hasPaidRegistrationFee($memberId)) {
            $restrictions[] = 'Registration fee has not been fully paid.';
        }

        $status = strtolower((string)($member['status'] ?? ''));
        if (in_array($status, ['suspended', 'defaulted', 'grace_period'], true)
            && !$paymentModel->hasPaidReactivationFee($memberId)) {
            $restrictions[] = 'Activation/reactivation fee has not been fully paid.';
        }

        return array_values(array_unique($restrictions));
    }

    private function activationOverrideRequested(): bool
    {
        return ($_POST['activation_override'] ?? '') === '1'
            || ($_POST['override_system_restrictions'] ?? '') === '1';
    }

    private function activationOverrideRequestedFromInput(array $input): bool
    {
        return !empty($input['override_system_restrictions']);
    }

    private function activateMemberWithAdminOverride(array $member): bool
    {
        $memberId = (int)($member['id'] ?? 0);
        if ($memberId <= 0) {
            return false;
        }

        $updateData = [
            'status' => 'active',
            'coverage_ends' => date('Y-m-d', strtotime('+1 year')),
        ];

        if (in_array(($member['status'] ?? ''), ['suspended', 'defaulted', 'grace_period'], true)) {
            $updateData['maturity_ends'] = date('Y-m-d', strtotime('+4 months'));
            $updateData['reactivated_at'] = date('Y-m-d H:i:s');
        }

        $updatedMember = $this->memberModel->update($memberId, $updateData);
        $updatedUser = true;
        if (!empty($member['user_id'])) {
            $updatedUser = $this->userModel->update($member['user_id'], ['status' => 'active']);
        }

        return (bool)$updatedMember && (bool)$updatedUser;
    }

    private function activateMemberByPolicy(array $member, Payment $paymentModel, bool $overrideSystemRestrictions): array
    {
        $memberId = (int)($member['id'] ?? 0);
        $restrictions = $this->getMemberActivationRestrictions($member, $paymentModel);
        if (!empty($restrictions) && !$overrideSystemRestrictions) {
            return [
                'success' => false,
                'requires_override' => true,
                'restrictions' => $restrictions,
            ];
        }

        if (!empty($restrictions) && $overrideSystemRestrictions) {
            return [
                'success' => $this->activateMemberWithAdminOverride($member),
                'requires_override' => false,
                'restrictions' => $restrictions,
            ];
        }

        $status = strtolower((string)($member['status'] ?? ''));
        if (in_array($status, ['suspended', 'defaulted', 'grace_period'], true)) {
            $activated = $this->memberModel->reactivateMember($memberId);
            if ($activated && !empty($member['user_id'])) {
                $this->userModel->update($member['user_id'], ['status' => 'active']);
            }

            return [
                'success' => (bool)$activated,
                'requires_override' => false,
                'restrictions' => [],
            ];
        }

        return [
            'success' => $paymentModel->activateMemberAfterRegistrationPayment($memberId),
            'requires_override' => false,
            'restrictions' => [],
        ];
    }

    /**
     * Admin Login Page
     */
    public function showLogin()
    {
        // Check if already logged in as admin
        if (isset($_SESSION['user_id']) && isset($_SESSION['user_role']) &&
            in_array($_SESSION['user_role'], ['super_admin', 'manager'])) {
            header('Location: /admin/dashboard');
            exit();
        }

        $data = [
            'title' => 'Admin Login - ' . APP_NAME,
            'error' => $_SESSION['error'] ?? null
        ];

        unset($_SESSION['error']);
        $this->view('admin.login', $data);
    }

    /**
     * Admin Login Process
     */
    public function login()
    {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $username = trim($_POST['username'] ?? '');
            $password = $_POST['password'] ?? '';

            if (empty($username) || empty($password)) {
                $_SESSION['error'] = 'Please fill in all fields.';
                header('Location: /admin/login');
                exit();
            }

            try {
                // Staff and agent credentials share the users table; agents may use
                // agent number, National ID, phone, or email.
                $loginUser = $this->userModel->findByAnyCredential($username);

                if (!$loginUser) {
                    // Also try to find by first_name as username for admin
                    $db = Database::getInstance();
                    $query = "SELECT * FROM users WHERE first_name = :first_name AND role IN ('super_admin', 'manager') LIMIT 1";
                    $loginUser = $db->fetch($query, ['first_name' => $username]);
                }

                if ($loginUser && in_array($loginUser['role'], ['super_admin', 'manager', 'agent'], true) &&
                    ($loginUser['status'] ?? 'pending') === 'active' &&
                    password_verify($password, $loginUser['password'])) {

                    $_SESSION['user_id'] = $loginUser['id'];
                    $_SESSION['user_role'] = $loginUser['role'];
                    $_SESSION['user_name'] = $loginUser['first_name'] . ' ' . $loginUser['last_name'];
                    $_SESSION['user_email'] = $loginUser['email'];

                    // Update last login
                    $db = Database::getInstance();
                    $db->execute("UPDATE users SET last_login = NOW() WHERE id = :id", ['id' => $loginUser['id']]);

                    if ($loginUser['role'] === 'agent') {
                        header('Location: /agent/dashboard');
                        exit();
                    }

                    header('Location: /admin/dashboard');
                    exit();
                }

                $_SESSION['error'] = 'Invalid admin credentials';
            } catch (Exception $e) {
                error_log('Admin login error: ' . $e->getMessage());
                $_SESSION['error'] = 'Login failed due to a server/database issue. Please verify database setup and try again.';
            }
        }

        header('Location: /admin-login');
        exit();
    }

    /**
     * Admin Logout
     */
    public function logout()
    {
        unset($_SESSION['user_id']);
        unset($_SESSION['user_role']);
        unset($_SESSION['user_name']);
        unset($_SESSION['user_email']);
        $_SESSION['success'] = 'You have been logged out successfully.';
        header('Location: /');
        exit();
    }

    /**
     * Admin Dashboard
     */
    public function dashboard()
    {
        $this->requireAdminAccess();

        // Gather dashboard statistics
        $data = [
            'title' => 'Admin Dashboard',
            'stats' => [
                'total_members' => $this->memberModel->getTotalMembers(),
                'active_members' => $this->memberModel->getActiveMembers(),
                'pending_members' => $this->memberModel->getPendingMembersCount(),
                'total_payments' => $this->paymentModel->getTotalPayments(),
                'monthly_revenue' => $this->paymentModel->getMonthlyRevenue(),
                'pending_claims' => $this->claimModel->getPendingClaimsCount(),
                'approved_claims' => $this->claimModel->getApprovedClaimsCount(),
                'total_commissions' => $this->agentModel->getTotalCommissions(),
                'active_agents' => $this->agentModel->getActiveAgentsCount(),
                'member_growth' => $this->memberModel->getMemberGrowth(),
                'contribution_count' => $this->paymentModel->getContributionCount()
            ],
            'recent_members' => $this->memberModel->getRecentMembers(5),
            'recent_payments' => $this->paymentModel->getRecentPayments(5),
            'recent_claims' => $this->claimModel->getRecentClaims(5),
            'recent_activities' => $this->getRecentActivities(5),
            'alerts' => $this->getDashboardAlerts()
        ];

        $this->view('admin.dashboard', $data);
    }

    /**
     * Member Management
     */
    public function members()
    {
        $this->requireAdminAccess();

        $search = $_GET['search'] ?? '';
        $status = $_GET['status'] ?? 'all';
        $package = $_GET['package'] ?? 'all';
        $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
        $perPage = 50; // Show 50 members per page for better performance

        // Keep Basic and Platinum books of business separable.
        $tier = in_array($_GET['tier'] ?? 'all', ['all', 'basic', 'platinum'], true) ? $_GET['tier'] : 'all';

        $members = $this->memberModel->getAllMembersWithDetails($search, $status, $package);

        $platinumTierMap = (new PlatinumCoverage())->tierMapByMember();
        foreach ($members as &$memberRow) {
            $memberTier = $platinumTierMap[(int) $memberRow['id']] ?? null;
            $memberRow['product_tier'] = $memberTier ? 'platinum' : 'basic';
            $memberRow['platinum_status'] = $memberTier;
        }
        unset($memberRow);

        $platinumMemberTotal = count(array_filter($members, fn($m) => $m['product_tier'] === 'platinum'));
        $basicMemberTotal = count($members) - $platinumMemberTotal;
        $pendingPlatinumApprovals = $this->db->fetchAll(
            "SELECT pc.id, pc.member_id, pc.covered_person_type, pc.requested_at, m.member_number,
                    COALESCE(c.label, CONCAT(u.first_name, ' ', u.last_name)) AS covered_person_name
             FROM platinum_coverages pc
             JOIN members m ON m.id = pc.member_id
             JOIN users u ON u.id = m.user_id
             LEFT JOIN member_corporate_members c ON pc.covered_person_type = 'corporate_member' AND c.id = pc.covered_person_id
             WHERE pc.status = 'pending_approval'
             ORDER BY pc.requested_at ASC LIMIT 3"
        );


        if ($tier !== 'all') {
            $members = array_values(array_filter($members, fn($m) => $m['product_tier'] === $tier));
        }

        // Calculate statistics
        $totalMembers = $this->memberModel->getTotalMembers();
        $activeMembers = $this->memberModel->getActiveMembers();
        $gracePeriodMembers = 0;
        $defaultRate = 0;

        // Count grace period members
        foreach ($members as $member) {
            if ($member['status'] === 'grace_period') {
                $gracePeriodMembers++;
            }
        }

        // Calculate default rate
        if ($totalMembers > 0) {
            $inactiveMembers = $this->memberModel->getInactiveMembers();
            $defaultRate = ($inactiveMembers / $totalMembers) * 100;
        }

        // Paginate members
        $totalItems = count($members);
        $totalPages = ceil($totalItems / $perPage);
        $offset = ($page - 1) * $perPage;
        $members = array_slice($members, $offset, $perPage);
        $members = $this->enrichMembersForManagement($members);
        $billingService = new PlatinumBillingService();
        foreach ($members as &$memberRow) {
            $accountSummary = $billingService->accountSummary($memberRow);
            $memberRow['account_monthly_amount'] = (float)$accountSummary['total'];
        }
        unset($memberRow);

        // Get pending approvals (members with pending status)
        $pendingMembers = $this->memberModel->getPendingMembers();
        $pending_approvals = [];

        // Ensure $pendingMembers is an array before iterating
        if (is_array($pendingMembers)) {
            foreach ($pendingMembers as $pending) {
                $pending_approvals[] = [
                    'id' => $pending['id'],
                    'name' => $pending['first_name'] . ' ' . $pending['last_name'],
                    'package' => $pending['package'] ?? 'Standard',
                    'tag' => 'AWAITING ACTIVATION',
                    'tag_class' => 'awaiting',
                    'code' => $pending['transaction_id'] ?? '',
                    'action_text' => !empty($pending['transaction_id']) ? 'Verify & Activate' : 'Validate Code'
                ];
            }
        }

        // Get most recent pending claim for emergency alert
        $recentClaims = $this->claimModel->getPendingClaims();
        $recent_claim = null;

        if (!empty($recentClaims)) {
            // Get the first pending claim
            $claim = $recentClaims[0];
            $recent_claim = [
                'id' => $claim['id'],
                'member_name' => $claim['first_name'] . ' ' . $claim['last_name'],
                'member_number' => $claim['member_number'] ?? 'N/A',
                'deceased_name' => $claim['deceased_name'] ?? 'N/A',
                'date_of_death' => $claim['date_of_death'] ?? null
            ];
        }

        $data = [
            'title' => 'Members - Admin',
            'members' => $members,
            'total_members' => count($members),
            'stats' => [
                'total_members' => $totalMembers,
                'grace_period' => $gracePeriodMembers,
                'default_rate' => $defaultRate
            ],
            'pending_approvals' => $pending_approvals,
            'recent_claim' => $recent_claim,
            'search' => $search,
            'status' => $status,
            'package' => $package,
            'tier' => $tier,
            'tier_counts' => [
                'all' => $basicMemberTotal + $platinumMemberTotal,
                'basic' => $basicMemberTotal,
                'platinum' => $platinumMemberTotal,
            ],
            'pending_platinum_approvals' => $pendingPlatinumApprovals,
            'packages' => $GLOBALS['membership_packages'] ?? [],
            'csrf_token' => $this->generateCsrfToken(),
            'pagination' => [
                'current_page' => $page,
                'total_pages' => $totalPages,
                'per_page' => $perPage,
                'total_items' => $totalItems
            ]
        ];

        $this->view('admin.members', $data);
    }

    public function archivedMembers()
    {
        $this->requireAdminAccess();

        $search = $_GET['search'] ?? '';
        $members = $this->memberModel->getArchivedMembersWithDetails($search);

        $this->view('admin.members-archived', [
            'title' => 'Archived Members - Admin',
            'members' => $members,
            'search' => $search,
        ]);
    }

    /**
     * Export Members to CSV
     */
    public function exportMembersCSV()
    {
        $this->requireAdminAccess();

        $search = $_GET['search'] ?? '';
        $status = $_GET['status'] ?? 'all';
        $package = $_GET['package'] ?? 'all';
        $requestedTier = $_GET['tier'] ?? 'all';
        $tier = in_array($requestedTier, ['all', 'basic', 'platinum'], true) ? $requestedTier : 'all';

        $members = $this->memberModel->getAllMembersWithDetails($search, $status, $package);
        $platinumMembers = (new PlatinumCoverage())->tierMapByMember();
        if ($tier !== 'all') {
            $members = array_values(array_filter($members, static function (array $member) use ($tier, $platinumMembers): bool {
                $memberTier = isset($platinumMembers[(int) $member['id']]) ? 'platinum' : 'basic';
                return $memberTier === $tier;
            }));
        }

        // Set headers for CSV download
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="members_' . date('Y-m-d_His') . '.csv"');
        header('Pragma: no-cache');
        header('Expires: 0');

        // Open output stream
        $output = fopen('php://output', 'w');

        // Add CSV headers
        fputcsv($output, [
            'Member Number',
            'First Name',
            'Last Name',
            'National ID',
            'Email',
            'Phone',
            'Package',
            'Product Tier',
            'Status',
            'Registration Date',
            'Last Payment Date',
            'Last Payment Amount'
        ], ',', '"', '\\', "\r\n");

        // Add member data
        foreach ($members as $member) {
            fputcsv($output, [
                $this->formatCsvIdentifier($member['member_number'] ?? ''),
                $member['first_name'] ?? '',
                $member['last_name'] ?? '',
                $this->formatCsvIdentifier($member['national_id'] ?? $member['id_number'] ?? ''),
                $member['email'] ?? '',
                $this->formatCsvIdentifier($member['phone'] ?? ''),
                $member['package'] ?? 'Standard',
                isset($platinumMembers[(int) $member['id']]) ? 'Platinum' : 'Basic',
                ucfirst($member['status'] ?? 'active'),
                $member['registration_date'] ?? $member['created_at'] ?? '',
                $member['last_payment_date'] ?? '',
                $member['last_payment_amount'] ?? ''
            ], ',', '"', '\\', "\r\n");
        }

        fclose($output);
        exit;
    }

    /**
     * Register New Member
     */
    public function registerMember()
    {
        $this->requireAdminAccess();

        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            // Show registration form
            global $membership_packages;
            $data = [
                'title' => 'Register New Member - Admin',
                'packages' => $membership_packages,
                'tier_definitions' => MembershipPricingService::getTierDefinitions(),
                'supports_file_number' => $this->memberModel->supportsFileNumber(),
                'agents' => $this->agentModel->getAssignableAgents(),
                'csrf_token' => $this->generateCsrfToken()
            ];

            $this->view('admin.register-member', $data);
            return;
        }

        // Handle POST - process registration
        try {
            $this->validateCsrf();
            $_SESSION['form_data'] = $_POST;

            // Collect and sanitize inputs
            $firstName = $this->sanitizeInput($_POST['first_name'] ?? '');
            $lastName = $this->sanitizeInput($_POST['last_name'] ?? '');
            $email = $this->sanitizeInput($_POST['email'] ?? '');
            $phoneRaw = $this->sanitizeInput($_POST['phone'] ?? '');
            $idNumber = $this->sanitizeInput($_POST['id_number'] ?? '');
            $fileNumber = $this->sanitizeInput($_POST['file_number'] ?? '');
            $dateOfBirth = $this->sanitizeInput($_POST['date_of_birth'] ?? '');
            $gender = $this->sanitizeInput($_POST['gender'] ?? 'male');
            $address = $this->sanitizeInput($_POST['address'] ?? '');
            $nextOfKin = $this->sanitizeInput($_POST['next_of_kin_name'] ?? '');
            $nextOfKinRelationship = $this->sanitizeInput($_POST['next_of_kin_relationship'] ?? '');
            $nextOfKinPhoneRaw = $this->sanitizeInput($_POST['next_of_kin_phone'] ?? '');
            $packageKey = $this->sanitizeInput($_POST['package'] ?? 'individual_below_70');
            $corporateMembers = $this->parseCorporateMembersFromPost();
            $corporateCoupleCount = count($corporateMembers);
            $password = $_POST['password'] ?? null;

            // Basic validation
            if (empty($firstName) || empty($lastName) || empty($phoneRaw) || empty($idNumber) || empty($dateOfBirth)) {
                $_SESSION['error'] = 'Please fill in all required fields.';
                $_SESSION['error_step'] = 1;
                $this->redirect('/admin/members/register');
                return;
            }

            // Agent attribution: 'office' (no agent) or an active agent ID, validated server-side.
            $attributionSelection = strtolower(trim((string)($_POST['agent_attribution'] ?? 'office')));
            $attributionAgent = ctype_digit($attributionSelection)
                ? ($this->agentModel->getAgentById((int)$attributionSelection) ?: null)
                : null;
            $attribution = Agent::resolveAttribution($attributionSelection, $attributionAgent);
            if (!$attribution['ok']) {
                $_SESSION['error'] = $attribution['message'];
                $_SESSION['error_step'] = 3;
                $this->redirect('/admin/members/register');
                return;
            }
            $attributedAgentId = $attribution['agent_id'];

            // Normalize phone
            $phone = formatKenyanPhone($phoneRaw);
            if (!$phone) {
                $_SESSION['error'] = 'Invalid phone number format.';
                $_SESSION['error_step'] = 2;
                $this->redirect('/admin/members/register');
                return;
            }

            // Check uniqueness: phone and ID
            $exists = $this->userModel->findByPhone($phone);
            if ($exists) {
                $_SESSION['error'] = 'This phone number is already registered. Use a different phone number or search the members table to update the existing record.';
                $_SESSION['error_step'] = 2;
                $this->redirect('/admin/members/register');
                return;
            }

            $email = $this->optionalMemberEmail($email);

            if (!empty($idNumber)) {
                $existing = $this->memberModel->findByNationalId($idNumber);
                if ($existing) {
                    $_SESSION['error'] = 'This National ID is already registered. Search the members table before creating a new record.';
                    $_SESSION['error_step'] = 1;
                    $this->redirect('/admin/members/register');
                    return;
                }
            }

            // Prepare password (raw — createUser() handles hashing)
            if (empty($password)) {
                $rawPassword = bin2hex(random_bytes(6));
            } else {
                if (strlen($password) < 8) {
                    $_SESSION['error'] = 'Password must be at least 8 characters.';
                    $_SESSION['error_step'] = 1;
                    $this->redirect('/admin/members/register');
                    return;
                }
                $rawPassword = $password;
            }

            // Start DB transaction
            $this->db->getConnection()->beginTransaction();

            // Create user (createUser() hashes the password internally)
            $userId = $this->userModel->createUser([
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $email ?: null,
                'phone' => $phone,
                'password' => $rawPassword,
                'role' => 'member',
                'status' => 'pending'
            ]);

            // Generate member number using canonical formatter
            $memberNumber = MemberNumberHelper::generateCanonical();

            global $membership_packages;
            if (empty($membership_packages[$packageKey])) {
                $_SESSION['error'] = 'Invalid package selected.';
                $_SESSION['error_step'] = 3;
                $this->db->getConnection()->rollBack();
                $this->redirect('/admin/members/register');
                return;
            }
            $normalizedPackage = $this->memberModel->normalizePackageTier($packageKey, $membership_packages[$packageKey]);

            $accountContribution = $this->calculateAccountMonthlyContribution($packageKey, $corporateMembers);
            $monthlyContribution = (float)$accountContribution['total_amount'];
            $corporateMembers = $accountContribution['line_items'];

            // Maturity ends default
            $maturityMonths = defined('MATURITY_PERIOD_UNDER_80') ? MATURITY_PERIOD_UNDER_80 : 4;
            $maturityEnds = date('Y-m-d', strtotime("+{$maturityMonths} months"));

            // Create member record
            $memberData = [
                'user_id' => $userId,
                'member_number' => $memberNumber,
                'id_number' => $idNumber,
                'date_of_birth' => $dateOfBirth,
                'gender' => $gender,
                'address' => $address,
                'next_of_kin' => $nextOfKin ?: null,
                'next_of_kin_relationship' => $nextOfKinRelationship ?: null,
                'next_of_kin_phone' => $nextOfKinPhoneRaw ? formatKenyanPhone($nextOfKinPhoneRaw) : null,
                'package' => $normalizedPackage,
                'package_key' => $packageKey,
                'corporate_couple_count' => $corporateCoupleCount,
                'monthly_contribution' => $monthlyContribution,
                'maturity_ends' => $maturityEnds,
                'status' => 'inactive',
                'created_at' => date('Y-m-d H:i:s')
            ];
            if ($this->memberModel->supportsFileNumber()) {
                $memberData['file_number'] = $fileNumber;
            }
            // Office registrations keep agent_id empty, so no agent reporting or commissions apply.
            if ($attributedAgentId !== null) {
                $memberData['agent_id'] = $attributedAgentId;
            }
            $memberId = $this->memberModel->create($memberData);
            if ($attributedAgentId !== null) {
                try {
                    $this->agentModel->updateMemberCount($attributedAgentId);
                } catch (Throwable $e) {
                    error_log('Agent member count refresh failed: ' . $e->getMessage());
                }
            }

            $this->corporateMemberModel->replaceForMember((int)$memberId, $corporateMembers);

            (new RegistrationPlanService())->apply((int)$memberId, (string)($_POST['platinum_opt_in'] ?? ''), $packageKey, $dateOfBirth);

            // Persist the invitation draft before registration commits.
            try {
                require_once __DIR__ . '/../services/SmsService.php';
                require_once __DIR__ . '/../controllers/AuthController.php';
                $inviteToken = AuthController::generateInviteToken($userId);
                $appUrl = defined('APP_URL') ? APP_URL : '';
                $inviteLink  = $appUrl . '/set-password?token=' . urlencode($inviteToken);
                (new RegistrationNotificationService())->send((int)$memberId, $inviteLink);
            } catch (Throwable $e) {
                error_log('Admin register invite SMS failed: ' . $e->getMessage());
                $_SESSION['warning'] = 'Member saved, but the invitation draft could not be prepared. Please check SMS review setup.';
            }

            $this->db->getConnection()->commit();

            // Optionally notify user (email optional)
            try {
                $emailSvc = new EmailService();
                if (!empty($email)) {
                    $emailSvc->sendRegistrationConfirmation($email, [
                        'name' => $firstName . ' ' . $lastName,
                        'member_number' => $memberNumber,
                        'monthly_contribution' => $monthlyContribution
                    ]);
                }
            } catch (Throwable $e) {
                error_log('Admin register email failed: ' . $e->getMessage());
            }


            $_SESSION['success'] = 'Member registered successfully.';
            unset($_SESSION['form_data']);
            $this->redirect('/admin/members');

        } catch (Throwable $e) {
            if ($this->db->getConnection()->inTransaction()) {
                $this->db->getConnection()->rollBack();
            }
            error_log('Admin register error: ' . $e->getMessage());
            $message = $e->getMessage();
            if (stripos($message, 'email') !== false && stripos($message, 'cannot be null') !== false) {
                $_SESSION['error'] = 'The database still requires email. Apply migration 027_optional_member_email.sql to enable registration without email.';
            } elseif (stripos($message, 'Duplicate entry') !== false || stripos($message, 'SQLSTATE[23000]') !== false) {
                if (stripos($message, 'id_number') !== false) {
                    $_SESSION['error'] = 'This National ID is already registered. Search the members table before creating a new record.';
                    $_SESSION['error_step'] = 1;
                } elseif (stripos($message, 'phone') !== false) {
                    $_SESSION['error'] = 'This phone number is already registered. Use a different phone number or update the existing record.';
                    $_SESSION['error_step'] = 2;
                } elseif (stripos($message, 'email') !== false) {
                    $_SESSION['error'] = 'This email address is already registered. Use a different email or leave it blank.';
                    $_SESSION['error_step'] = 2;
                } else {
                    $_SESSION['error'] = 'A unique field already exists in the database. Please check National ID, phone, and email.';
                }
            } else {
                $_SESSION['error'] = 'Failed to register member: ' . $message;
            }
            $this->redirect('/admin/members/register');
        }
    }

    /**
     * Activate Member
     */
    public function activateMember($id = null)
    {
        $this->requireAdminAccess();
        $returnTo = $_POST['return_to'] ?? '/admin/members';
        if (!is_string($returnTo) || strpos($returnTo, '/admin/') !== 0) {
            $returnTo = '/admin/members';
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $memberId = $id ?? ($_POST['member_id'] ?? 0);

            if ($memberId) {
                $member = $this->memberModel->find($memberId);

                if (!$member) {
                    $_SESSION['error'] = 'Member not found.';
                    $this->redirect('/admin/members');
                    return;
                }

                $paymentModel = new Payment();
                $activationResult = $this->activateMemberByPolicy(
                    $member,
                    $paymentModel,
                    $this->activationOverrideRequested()
                );

                if (!empty($activationResult['requires_override'])) {
                    $_SESSION['error'] = 'Activation is blocked by system checks: ' . implode(' ', $activationResult['restrictions']) . ' Confirm override to activate anyway.';
                    $this->redirect($returnTo);
                    return;
                }

                if (empty($activationResult['success'])) {
                    $_SESSION['error'] = 'Activation could not be completed.';
                    $this->redirect($returnTo);
                    return;
                }

                $_SESSION['success'] = !empty($activationResult['restrictions'])
                    ? 'Member activated with admin override.'
                    : 'Member activated successfully!';
            } else {
                $_SESSION['error'] = 'Invalid member ID.';
            }
        }

        $this->redirect($returnTo);
    }

/**
     * Deactivate Member
     */
    public function deactivateMember($id = null)
    {
        $this->requireAdminAccess();

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $memberId = $id ?? ($_POST['member_id'] ?? 0);

            if ($memberId) {
                // Update member status
                $this->memberModel->update($memberId, ['status' => 'inactive']);

                // Update user status
                $member = $this->memberModel->find($memberId);
                if ($member) {
                    $this->userModel->update($member['user_id'], ['status' => 'inactive']);
                }

                $_SESSION['success'] = 'Member deactivated successfully!';
            } else {
                $_SESSION['error'] = 'Invalid member ID.';
            }
        }

        $this->redirect('/admin/members');
    }

    /**
     * Bulk Approve Members - Activate multiple pending members at once
     * FIXED: Implemented previously unimplemented bulk approval feature
     */
    public function bulkApproveMembers()
    {
        $this->requireAdminAccess();

        header('Content-Type: application/json');

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo json_encode(['success' => false, 'message' => 'Invalid request method']);
            exit();
        }

        try {
            $input = json_decode(file_get_contents('php://input'), true);
            $memberIds = $input['member_ids'] ?? [];
            $overrideSystemRestrictions = $this->activationOverrideRequestedFromInput($input ?: []);

            if (empty($memberIds)) {
                $pendingMembers = $this->memberModel->getPendingMembers();
                $memberIds = array_column($pendingMembers ?: [], 'id');
                if (empty($memberIds)) {
                    echo json_encode(['success' => false, 'message' => 'No pending members found']);
                    exit();
                }
            }

            $paymentModel = new Payment();
            $activatedCount = 0;
            $skippedCount = 0;
            $errors = [];

            $db = Database::getInstance()->getConnection();
            $db->beginTransaction();

            foreach ($memberIds as $memberId) {
                try {
                    $member = $this->memberModel->find($memberId);

                    if (!$member) {
                        $errors[] = "Member ID {$memberId} not found";
                        $skippedCount++;
                        continue;
                    }

                    $activationResult = $this->activateMemberByPolicy($member, $paymentModel, $overrideSystemRestrictions);
                    if (!empty($activationResult['requires_override'])) {
                        $errors[] = "Member {$member['member_number']}: Requires override - " . implode(' ', $activationResult['restrictions']);
                        $skippedCount++;
                        continue;
                    }

                    if (empty($activationResult['success'])) {
                        $errors[] = "Member {$member['member_number']}: Activation could not be completed";
                        $skippedCount++;
                        continue;
                    }

                    $activatedCount++;

                } catch (Exception $e) {
                    $errors[] = "Member ID {$memberId}: " . $e->getMessage();
                    $skippedCount++;
                }
            }

            $db->commit();

            echo json_encode([
                'success' => true,
                'message' => "{$activatedCount} members activated, {$skippedCount} skipped",
                'activated_count' => $activatedCount,
                'skipped_count' => $skippedCount,
                'requires_override' => !$overrideSystemRestrictions && $skippedCount > 0 && !empty($errors),
                'errors' => $errors
            ]);
            exit();

        } catch (Exception $e) {
            $db = Database::getInstance()->getConnection();
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            error_log('Bulk approve error: ' . $e->getMessage());
            echo json_encode(['success' => false, 'message' => 'Error: ' . $e->getMessage()]);
            exit();
        }
    }

    /**
     * Bulk Reactivate Members - Restore suspended members
     * FIXED: Implemented previously unimplemented bulk reactivation feature
     */
    public function bulkReactivateMembers()
    {
        $this->requireAdminAccess();

        header('Content-Type: application/json');

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo json_encode(['success' => false, 'message' => 'Invalid request method']);
            exit();
        }

        try {
            $input = json_decode(file_get_contents('php://input'), true);
            $memberIds = $input['member_ids'] ?? [];
            $overrideSystemRestrictions = $this->activationOverrideRequestedFromInput($input ?: []);

            if (empty($memberIds)) {
                $memberIds = array_column($this->memberModel->getInactiveMembersList() ?: [], 'id');
                if (empty($memberIds)) {
                    echo json_encode(['success' => false, 'message' => 'No inactive members found']);
                    exit();
                }
            }

            $reactivatedCount = 0;
            $skippedCount = 0;
            $errors = [];
            $paymentModel = new Payment();

            $db = Database::getInstance()->getConnection();
            $db->beginTransaction();

            foreach ($memberIds as $memberId) {
                try {
                    $member = $this->memberModel->find($memberId);

                    if (!$member) {
                        $errors[] = "Member ID {$memberId} not found";
                        $skippedCount++;
                        continue;
                    }

                    $activationResult = $this->activateMemberByPolicy($member, $paymentModel, $overrideSystemRestrictions);
                    if (!empty($activationResult['requires_override'])) {
                        $errors[] = "Member {$member['member_number']}: Requires override - " . implode(' ', $activationResult['restrictions']);
                        $skippedCount++;
                        continue;
                    }

                    if (empty($activationResult['success'])) {
                        $errors[] = "Member {$member['member_number']}: Reactivation could not be completed";
                        $skippedCount++;
                        continue;
                    }

                    $reactivatedCount++;

                } catch (Exception $e) {
                    $errors[] = "Member ID {$memberId}: " . $e->getMessage();
                    $skippedCount++;
                }
            }

            $db->commit();

            echo json_encode([
                'success' => true,
                'message' => "{$reactivatedCount} members reactivated, {$skippedCount} skipped",
                'reactivated_count' => $reactivatedCount,
                'skipped_count' => $skippedCount,
                'requires_override' => !$overrideSystemRestrictions && $skippedCount > 0 && !empty($errors),
                'errors' => $errors
            ]);
            exit();

        } catch (Exception $e) {
            $db = Database::getInstance()->getConnection();
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            error_log('Bulk reactivate error: ' . $e->getMessage());
            echo json_encode(['success' => false, 'message' => 'Error: ' . $e->getMessage()]);
            exit();
        }
    }

    /**
     * View Individual Member Details
     */
    public function viewMember($id)
    {
        $this->requireAdminAccess();

        $returnTier = in_array($_GET['return_tier'] ?? '', ['basic', 'platinum'], true)
            ? $_GET['return_tier']
            : '';
        $memberManagementUrl = '/admin/members' . ($returnTier !== '' ? '?tier=' . $returnTier : '');
        $memberProfileUrl = '/admin/members/view/' . (int)$id . ($returnTier !== '' ? '?return_tier=' . $returnTier : '');

        // Get member details (include user email/phone)
        $member = $this->memberModel->getMemberById($id);

        if (!$member) {
            $_SESSION['error'] = 'Member not found.';
            $this->redirect('/admin/members');
            return;
        }

        // Get member statistics
        $payments = $this->paymentModel->getMemberPayments($id);
        $totalContributions = array_sum(array_column($payments, 'amount'));
        $lastPayment = !empty($payments) ? $payments[0] : null;

        // Calculate membership duration
        $membershipMonths = 0;
        if (!empty($member['registration_date'])) {
            $registrationDate = new DateTime($member['registration_date']);
            $now = new DateTime();
            $membershipMonths = $registrationDate->diff($now)->m + ($registrationDate->diff($now)->y * 12);
        } elseif (!empty($member['created_at'])) {
            $registrationDate = new DateTime($member['created_at']);
            $now = new DateTime();
            $membershipMonths = $registrationDate->diff($now)->m + ($registrationDate->diff($now)->y * 12);
        }

        $corporateMembers = $this->corporateMemberModel->getActiveForMember((int)$id) ?: [];
        $beneficiaries = $this->beneficiaryModel->getActiveBeneficiaries((int)$id) ?: [];
        $billingService = new PlatinumBillingService();
        $accountMonthlyAmount = $billingService->monthlyAmount($member);
        $accountContributionBreakdown = $billingService->accountSummary($member)['breakdown'];
        $platinumCoverages = (new PlatinumCoverage())->forMember((int) $id);
        $platinumMigrationOptions = [];
        $pricingService = new PlatinumPricingService();
        $principalQuote = $pricingService->quote(
            PlatinumPricingService::resolvePackageKey($member),
            $member['date_of_birth'] ?? null
        );
        $platinumMigrationOptions['principal'] = [
            'quote' => (float) ($principalQuote['amount'] ?? 0),
            'token' => $principalQuote ? PlatinumPricingService::quoteToken((int)$id, 'principal', null, $principalQuote) : '',
            'active' => false,
            'basic_amount' => MembershipPricingService::resolveSelectedPackageAmount(
                PlatinumPricingService::resolvePackageKey($member),
                $GLOBALS['membership_packages'] ?? []
            ),
            'current_charge' => 0,
        ];
        foreach ($corporateMembers as $corporateMember) {
            $corporateId = (int) ($corporateMember['id'] ?? 0);
            $corporateQuote = $pricingService->quote(
                (string) ($corporateMember['package_key'] ?? ''),
                $corporateMember['date_of_birth'] ?? null
            );
            $platinumMigrationOptions['corporate_' . $corporateId] = [
                'quote' => (float) ($corporateQuote['amount'] ?? 0),
                'token' => $corporateQuote ? PlatinumPricingService::quoteToken((int)$id, 'corporate_member', $corporateId, $corporateQuote) : '',
                'active' => false,
                'basic_amount' => MembershipPricingService::resolveSelectedPackageAmount(
                    (string) ($corporateMember['package_key'] ?? ''),
                    $GLOBALS['membership_packages'] ?? []
                ),
                'current_charge' => 0,
            ];
        }
        foreach ($platinumCoverages as $coverage) {
            if (($coverage['status'] ?? '') !== 'active') {
                continue;
            }
            $optionKey = ($coverage['covered_person_type'] ?? '') === 'corporate_member'
                ? 'corporate_' . (int) ($coverage['covered_person_id'] ?? 0)
                : 'principal';
            if (isset($platinumMigrationOptions[$optionKey])) {
                $platinumMigrationOptions[$optionKey]['current_charge'] = (float) ($coverage['monthly_contribution'] ?? 0);
                $platinumMigrationOptions[$optionKey]['active'] = true;
            }
        }
        $accountSmsPreview = null;
        $accountSmsError = null;
        try { $accountSmsPreview = (new AccountChangeNotificationService())->preview($member); }
        catch (Throwable $e) { $accountSmsError = $e instanceof RuntimeException ? $e->getMessage() : 'The account SMS preview is unavailable. Please reload after reviewing the packages.'; }
        $platinumGroupSummaries = (new PlatinumCoverage())->accountSummariesByMember()[(int)$id] ?? [];
        $coverageSummary = $this->memberModel->getPlanCoverageSummary($member);
        $dependantRelationshipOptions = $this->relationshipOptionsForMember($member, $beneficiaries);
        $activationRestrictions = $this->getMemberActivationRestrictions($member, new Payment());
        $dependantRestrictions = [];
        if (strtolower((string)($member['status'] ?? '')) !== 'active') {
            $dependantRestrictions[] = 'Member is not active. Dependant addition requires admin override until status restrictions are cleared.';
        }

        $membershipPlanData = [];
        foreach (($GLOBALS['membership_packages'] ?? []) as $packageKey => $packageOption) {
            if (!empty($packageOption['legacy_alias'])) continue;
            $membershipPlanData[$packageKey] = [
                'name' => $packageOption['name'] ?? $packageKey,
                'monthly_contribution' => (float)($packageOption['monthly_contribution'] ?? 0),
            ];
        }

        // Enrich member with agent contact details for display (agent number/phone/email)
        if (!empty($member['agent_id'])) {
            $agent = $this->agentModel->getAgentById($member['agent_id']);
            if ($agent) {
                $member['agent_number'] = $agent['agent_number'] ?? ($member['agent_number'] ?? null);
                $member['agent_phone'] = $agent['phone'] ?? null;
                // Agent email may be stored on agents.email or users.email (user_email alias)
                $member['agent_email'] = $agent['email'] ?? $agent['user_email'] ?? null;
            }
        }

        $data = [
            'title' => 'Member Details - Admin',
            'member' => $member,
            'member_management_url' => $memberManagementUrl,
            'member_profile_url' => $memberProfileUrl,
            'payments' => $payments,
            'beneficiaries' => $beneficiaries,
            'corporate_members' => $corporateMembers,
            'coverage_summary' => $coverageSummary,
            'dependant_relationship_options' => $dependantRelationshipOptions,
            'activation_restrictions' => $activationRestrictions,
            'dependant_restrictions' => $dependantRestrictions,
            'packages' => $GLOBALS['membership_packages'] ?? [],
            'membershipPlanData' => $membershipPlanData,
            'platinum_coverages' => $platinumCoverages,
            'platinum_group_summaries' => $platinumGroupSummaries,
            'account_monthly_amount' => $accountMonthlyAmount,
            'account_contribution_breakdown' => $accountContributionBreakdown,
            'platinum_migration_options' => $platinumMigrationOptions,
            'account_sms_preview' => $accountSmsPreview,
            'account_sms_error' => $accountSmsError,
            'csrf_token' => $this->generateCsrfToken(),
            'stats' => [
                'total_contributions' => $totalContributions,
                'last_payment_date' => $lastPayment ? $lastPayment['payment_date'] : null,
                'membership_months' => $membershipMonths
            ]
        ];

        $this->view('admin.member-details', $data);
    }

    /**
     * Edit Member Page
     */
    public function editMember($id)
    {
        $this->requireAdminAccess();

        $member = $this->memberModel->getMemberById($id);

        if (!$member) {
            $_SESSION['error'] = 'Member not found.';
            $this->redirect('/admin/members');
            return;
        }

        $data = [
            'title' => 'Edit Member - Admin',
            'member' => $member,
            'packages' => $GLOBALS['membership_packages'] ?? [],
            'csrf_token' => $this->generateCsrfToken()
        ];

        $this->view('admin.member-edit', $data);
    }

    /**
     * Update Member
     */
    public function updateMember($id)
    {
        $this->requireAdminAccess();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('/admin/members/edit/' . $id);
            return;
        }

        $member = $this->memberModel->getMemberById($id);
        if (!$member) {
            $_SESSION['error_message'] = 'Member not found.';
            $this->redirect('/admin/members');
            return;
        }

        $returnTo = $_POST['return_to'] ?? '/admin/members';
        if (!is_string($returnTo) || strpos($returnTo, '/admin/') !== 0) {
            $returnTo = '/admin/members';
        }

        $phone = formatKenyanPhone($_POST['phone'] ?? '');
        if (!$phone) {
            $_SESSION['error_message'] = 'Invalid phone number format.';
            $this->redirect($returnTo);
            return;
        }

        global $membership_packages;
        $packageKey = $_POST['package_key'] ?? ($_POST['package'] ?? ($member['package_key'] ?? 'individual_below_70'));
        if (!isset($membership_packages[$packageKey])) {
            $_SESSION['error_message'] = 'Invalid membership package selected.';
            $this->redirect($returnTo);
            return;
        }

        try {
            $corporateMembers = array_key_exists('corporate_members', $_POST)
                ? $this->parseCorporateMembersFromPost()
                : ($this->corporateMemberModel->getActiveForMember((int)$id) ?: []);
        } catch (Throwable $e) {
            $_SESSION['error_message'] = $this->friendlyErrorMessage($e, 'We could not process the selected corporate member package.');
            $this->redirect($returnTo);
            return;
        }
        $corporateCoupleCount = count($corporateMembers);
        $normalizedPackage = $this->memberModel->normalizePackageTier($packageKey, $membership_packages[$packageKey]);
        $accountContribution = $this->calculateAccountMonthlyContribution($packageKey, $corporateMembers);
        $monthlyContribution = (float)$accountContribution['total_amount'];
        $corporateMembers = $accountContribution['line_items'];

        $memberStatus = $_POST['status'] ?? 'active';
        $previousStatus = $member['status'] ?? '';
        $previousMonthlyContribution = (new PlatinumBillingService())->monthlyAmount($member);
        $userStatus = in_array($memberStatus, ['active', 'inactive', 'suspended'], true) ? $memberStatus : 'inactive';

        $memberUserData = [
            'first_name' => $_POST['first_name'] ?? '',
            'last_name' => $_POST['last_name'] ?? '',
            'phone' => $phone,
            'email' => $_POST['email'] ?? '',
            'status' => $userStatus,
        ];

        $memberRecordData = [
            'id_number' => $_POST['id_number'] ?? '',
            'address' => $_POST['address'] ?? '',
            'package' => $normalizedPackage,
            'package_key' => $packageKey,
            'corporate_couple_count' => $corporateCoupleCount,
            'monthly_contribution' => $monthlyContribution,
            'status' => $memberStatus,
            'date_of_birth' => $_POST['date_of_birth'] ?? null,
            'gender' => $_POST['gender'] ?? null,
            'next_of_kin' => $_POST['nok_name'] ?? '',
            'next_of_kin_relationship' => $_POST['nok_relationship'] ?? '',
            'next_of_kin_phone' => !empty($_POST['nok_phone']) ? formatKenyanPhone($_POST['nok_phone']) : null
        ];
        if (array_key_exists('file_number', $member)) {
            $memberRecordData['file_number'] = $this->sanitizeInput($_POST['file_number'] ?? '');
        }

        try {
            $this->db->getConnection()->beginTransaction();
            $updatedUser = $this->userModel->update($member['user_id'], $memberUserData);
            $updatedMember = $this->memberModel->update($id, $memberRecordData);
            $this->corporateMemberModel->replaceForMember((int)$id, $corporateMembers);
            $this->refreshActivePlatinumPrices((int)$id, array_merge($member, $memberRecordData));

            if ($updatedUser && $updatedMember) {
                $this->db->insert('activity_logs', ['user_id' => (int)$_SESSION['user_id'], 'action' => 'member_package_saved', 'details' => json_encode(['member_id' => (int)$id, 'before_package_key' => $member['package_key'] ?? null, 'after_package_key' => $packageKey, 'before_account_amount' => $previousMonthlyContribution, 'after_account_amount' => (new PlatinumBillingService())->monthlyAmount(array_merge($member, $memberRecordData))])]);
                $this->db->getConnection()->commit();
                $updatedMemberData = $this->memberModel->getMemberWithUser((int)$id);
                $updatedAccountContribution = $updatedMemberData
                    ? (new PlatinumBillingService())->monthlyAmount($updatedMemberData)
                    : $monthlyContribution;
                $_SESSION['success_message'] = 'Member updated successfully!';
                $this->notifyMemberManagementChange($member, $memberStatus, $previousStatus);
                $this->notifyContributionChange(
                    ['id' => (int)$id, 'first_name' => $memberUserData['first_name'], 'last_name' => $memberUserData['last_name'], 'phone' => $phone],
                    $previousMonthlyContribution,
                    $updatedAccountContribution,
                    ['old_package' => PlatinumPricingService::resolvePackageKey($member), 'new_package' => PlatinumPricingService::canonicalPackageKey($packageKey)]
                );
            } else {
                $this->db->getConnection()->rollBack();
                $_SESSION['error_message'] = 'Failed to update member.';
            }
        } catch (Throwable $e) {
            if ($this->db->getConnection()->inTransaction()) {
                $this->db->getConnection()->rollBack();
            }
            $_SESSION['error_message'] = $this->friendlyErrorMessage($e, 'Failed to update member.');
        }

        $this->redirect($returnTo);
    }

    public function updateMemberCorporateMembers($id)
    {
        $this->requireAdminAccess();
        $returnTo = $_POST['return_to'] ?? '/admin/members/view/' . (int)$id;
        if (!is_string($returnTo) || strpos($returnTo, '/admin/') !== 0) {
            $returnTo = '/admin/members/view/' . (int)$id;
        }

        try {
            $this->validateCsrf();
            $member = $this->memberModel->getMemberById((int)$id);
            if (!$member) {
                throw new Exception('Member not found.');
            }

            $corporateMembers = $this->parseCorporateMembersFromPost();
            $previousMonthlyContribution = (new PlatinumBillingService())->monthlyAmount($member);
            $accountContribution = $this->calculateAccountMonthlyContribution(
                PlatinumPricingService::resolvePackageKey($member),
                $corporateMembers
            );

            $this->db->getConnection()->beginTransaction();
            $this->corporateMemberModel->replaceForMember((int)$id, $accountContribution['line_items']);
            $this->memberModel->update((int)$id, [
                'corporate_couple_count' => count($accountContribution['line_items']),
                'monthly_contribution' => (float)$accountContribution['total_amount'],
            ]);
            $this->refreshActivePlatinumPrices((int)$id, $member);
            $this->db->insert('activity_logs', ['user_id' => (int)$_SESSION['user_id'], 'action' => 'corporate_packages_saved', 'details' => json_encode(['member_id' => (int)$id, 'packages' => $accountContribution['line_items'], 'before_account_amount' => $previousMonthlyContribution, 'after_account_amount' => (new PlatinumBillingService())->monthlyAmount($member)])]);
            $this->db->getConnection()->commit();

            $updatedMemberData = $this->memberModel->getMemberWithUser((int)$id);
            $updatedAccountContribution = $updatedMemberData
                ? (new PlatinumBillingService())->monthlyAmount($updatedMemberData)
                : (float)$accountContribution['total_amount'];

            $this->notifyContributionChange(
                $member,
                $previousMonthlyContribution,
                $updatedAccountContribution,
                ['type' => 'household_update']
            );
            $_SESSION['success_message'] = 'Corporate members updated successfully.';
        } catch (Throwable $e) {
            if ($this->db->getConnection()->inTransaction()) {
                $this->db->getConnection()->rollBack();
            }
            $_SESSION['error_message'] = $this->friendlyErrorMessage($e, 'Failed to update corporate members.');
        }

        $this->redirect($returnTo);
    }

    public function addMemberDependant($id)
    {
        $this->requireAdminAccess();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('/admin/members');
            return;
        }

        try {
            $this->validateCsrf();
        } catch (Throwable $e) {
            $_SESSION['error_message'] = 'Security check failed. Please try again.';
            $this->redirect('/admin/members');
            return;
        }

        $returnTo = $_POST['return_to'] ?? '/admin/members';
        if (!is_string($returnTo) || strpos($returnTo, '/admin/') !== 0) {
            $returnTo = '/admin/members';
        }

        try {
            $member = $this->memberModel->getMemberById((int)$id);
            if (!$member) {
                throw new Exception('Member not found.');
            }

            $relationship = $this->sanitizeInput($_POST['relationship'] ?? '');
            $fullName = $this->sanitizeInput($_POST['full_name'] ?? '');
            $idNumber = $this->sanitizeInput($_POST['id_number'] ?? '');
            $dateOfBirth = $this->sanitizeInput($_POST['date_of_birth'] ?? '');
            $phoneInput = $this->sanitizeInput($_POST['phone_number'] ?? '');

            $existingDependants = $this->beneficiaryModel->getActiveBeneficiaries((int)$id) ?: [];
            // validateDependentAddition runs evaluateDependentCoverageForAddition plus admin-only override checks.
            $policy = $this->memberModel->validateDependentAddition($member, $existingDependants, [
                'full_name' => $fullName,
                'relationship' => $relationship,
                'id_number' => $idNumber,
                'date_of_birth' => $dateOfBirth,
            ], [
                'allow_override' => true,
                'override_requested' => ($_POST['dependant_override'] ?? '') === '1',
            ]);
            if (empty($policy['allowed'])) {
                throw new Exception((string)($policy['message'] ?? 'Please review dependant details.'));
            }

            $coverageOwnerId = (int) ($_POST['coverage_owner_id'] ?? 0);
            $this->beneficiaryModel->addBeneficiary([
                'member_id' => (int)$id,
                'coverage_owner_type' => $coverageOwnerId > 0 ? 'corporate_member' : 'principal',
                'coverage_owner_id' => $coverageOwnerId > 0 ? $coverageOwnerId : null,
                'full_name' => $fullName,
                'relationship' => $policy['relationship'] ?? $relationship,
                'id_number' => $idNumber,
                'date_of_birth' => $dateOfBirth,
                'phone_number' => $phoneInput !== '' ? formatKenyanPhone($phoneInput) : null,
                'percentage' => 0,
            ]);

            $_SESSION['success_message'] = 'Dependant added successfully.';
        } catch (Throwable $e) {
            error_log('Failed to add dependant: ' . $e->getMessage());
            $message = trim($e->getMessage());
            if (stripos($message, 'SQLSTATE') !== false || stripos($message, 'Duplicate entry') !== false) {
                $message = 'A dependant with the same unique details may already exist. Check the ID or birth certificate number.';
            }
            $_SESSION['error_message'] = 'Failed to add dependant. ' . ($message !== '' ? $message : 'Please review the information and try again.');
        }

        $this->redirect($returnTo);
    }

    public function updateMemberDependant($id)
    {
        $this->requireAdminAccess();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('/admin/members');
            return;
        }

        $returnTo = $_POST['return_to'] ?? '/admin/members/view/' . (int)$id;
        if (!is_string($returnTo) || strpos($returnTo, '/admin/') !== 0) {
            $returnTo = '/admin/members/view/' . (int)$id;
        }

        try {
            $this->validateCsrf();

            $member = $this->memberModel->getMemberById((int)$id);
            if (!$member) {
                throw new Exception('Member not found.');
            }

            $dependantId = (int)($_POST['dependant_id'] ?? 0);
            $dependant = $this->beneficiaryModel->find($dependantId);
            if (!$dependant || (int)($dependant['member_id'] ?? 0) !== (int)$id) {
                throw new Exception('Dependant not found for this member.');
            }

            $fullName = $this->sanitizeInput($_POST['full_name'] ?? '');
            $relationship = $this->sanitizeInput($_POST['relationship'] ?? '');
            $idNumber = $this->sanitizeInput($_POST['id_number'] ?? '');
            $dateOfBirth = $this->sanitizeInput($_POST['date_of_birth'] ?? '');
            $phoneInput = $this->sanitizeInput($_POST['phone_number'] ?? '');

            $existingDependants = array_filter(
                $this->beneficiaryModel->getActiveBeneficiaries((int)$id) ?: [],
                static fn($item) => (int)($item['id'] ?? 0) !== $dependantId
            );
            $policy = $this->memberModel->validateDependentAddition($member, $existingDependants, [
                'full_name' => $fullName,
                'relationship' => $relationship,
                'id_number' => $idNumber,
                'date_of_birth' => $dateOfBirth,
            ], [
                'allow_override' => true,
                'override_requested' => true,
            ]);
            if (empty($policy['allowed'])) {
                throw new Exception((string)($policy['message'] ?? 'Please review dependant details.'));
            }

            $this->beneficiaryModel->updateBeneficiary($dependantId, [
                'full_name' => $fullName,
                'relationship' => $policy['relationship'] ?? $relationship,
                'id_number' => $idNumber,
                'date_of_birth' => $dateOfBirth,
                'phone_number' => $phoneInput !== '' ? formatKenyanPhone($phoneInput) : null,
                'percentage' => 0,
            ]);

            $_SESSION['success_message'] = 'Dependant updated successfully.';
        } catch (Throwable $e) {
            $_SESSION['error_message'] = $this->friendlyErrorMessage($e, 'Failed to update dependant.');
        }

        $this->redirect($returnTo);
    }

    public function deleteMemberDependant($id)
    {
        $this->requireAdminAccess();

        $returnTo = $_POST['return_to'] ?? '/admin/members/view/' . (int)$id;
        if (!is_string($returnTo) || strpos($returnTo, '/admin/') !== 0) {
            $returnTo = '/admin/members/view/' . (int)$id;
        }

        try {
            $this->validateCsrf();

            $dependantId = (int)($_POST['dependant_id'] ?? 0);
            $dependant = $this->beneficiaryModel->find($dependantId);
            if (!$dependant || (int)($dependant['member_id'] ?? 0) !== (int)$id) {
                throw new Exception('Dependant not found for this member.');
            }

            $this->beneficiaryModel->deactivateBeneficiary($dependantId);
            $_SESSION['success_message'] = 'Dependant deleted successfully.';
        } catch (Throwable $e) {
            $_SESSION['error_message'] = $this->friendlyErrorMessage($e, 'Failed to delete dependant.');
        }

        $this->redirect($returnTo);
    }

    public function deleteMemberCorporateMember($id)
    {
        $this->requireAdminAccess();

        $returnTo = $_POST['return_to'] ?? '/admin/members/view/' . (int)$id;
        if (!is_string($returnTo) || strpos($returnTo, '/admin/') !== 0) {
            $returnTo = '/admin/members/view/' . (int)$id;
        }

        try {
            $this->validateCsrf();

            $corporateId = (int)($_POST['corporate_member_id'] ?? 0);
            $corporate = $this->corporateMemberModel->find($corporateId);
            if (!$corporate || (int)($corporate['member_id'] ?? 0) !== (int)$id) {
                throw new Exception('Corporate member not found for this profile.');
            }

            $this->corporateMemberModel->delete($corporateId);

            $member = $this->memberModel->getMemberById((int)$id);
            if ($member) {
                $remainingCorporate = $this->corporateMemberModel->getActiveForMember((int)$id) ?: [];
                $accountContribution = $this->calculateAccountMonthlyContribution(
                    (string)($member['package_key'] ?? ''),
                    $remainingCorporate
                );
                $this->memberModel->update((int)$id, [
                    'corporate_couple_count' => count($remainingCorporate),
                    'monthly_contribution' => (float)($accountContribution['total_amount'] ?? 0),
                ]);
            }

            $_SESSION['success_message'] = 'Corporate member deleted successfully.';
        } catch (Throwable $e) {
            $_SESSION['error_message'] = $this->friendlyErrorMessage($e, 'Failed to delete corporate member.');
        }

        $this->redirect($returnTo);
    }

    public function deleteOrArchiveMember($id)
    {
        $this->requireAdminAccess();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('/admin/members');
            return;
        }

        try {
            $this->validateCsrf();
        } catch (Throwable $e) {
            $_SESSION['error_message'] = 'Security check failed. Please try again.';
            $this->redirect('/admin/members');
            return;
        }

        $memberId = (int)$id;
        $member = $this->memberModel->getMemberById($memberId);
        if (!$member) {
            $_SESSION['error_message'] = 'Member not found.';
            $this->redirect('/admin/members');
            return;
        }

        $confirmation = trim((string)($_POST['confirm_member_number'] ?? ''));
        if ($confirmation !== (string)($member['member_number'] ?? '')) {
            $_SESSION['error_message'] = 'Member number confirmation did not match. No changes were made.';
            $this->redirect('/admin/members');
            return;
        }

        $reason = $this->sanitizeInput($_POST['archive_reason'] ?? '');

        try {
            $this->db->getConnection()->beginTransaction();

            if ($this->memberModel->canHardDelete($memberId)) {
                $userId = (int)($member['user_id'] ?? 0);
                $this->memberModel->delete($memberId);
                if ($userId > 0) {
                    $this->userModel->delete($userId);
                }
                $message = 'Member permanently deleted because no payments or claims were attached.';
            } else {
                $this->memberModel->archiveMember($memberId, $_SESSION['user_id'] ?? null, $reason);
                if (!empty($member['user_id'])) {
                    $this->userModel->update($member['user_id'], ['status' => 'inactive']);
                }
                $message = 'Member archived because payments or claims history exists.';
            }

            $this->db->getConnection()->commit();
            $_SESSION['success_message'] = $message;
        } catch (Throwable $e) {
            if ($this->db->getConnection()->inTransaction()) {
                $this->db->getConnection()->rollBack();
            }
            error_log('Member delete/archive error: ' . $e->getMessage());
            $_SESSION['error_message'] = $this->friendlyErrorMessage($e, 'Failed to delete or archive member.');
        }

        $this->redirect('/admin/members');
    }

    private function notifyMemberManagementChange(array $member, string $newStatus, string $previousStatus): void
    {
        if (empty($member['user_id'])) {
            return;
        }

        try {
            $subject = $newStatus !== $previousStatus ? 'Membership status updated' : 'Member profile updated';
            $statusText = ucwords(str_replace('_', ' ', $newStatus));
            $message = $newStatus !== $previousStatus
                ? "Your SHENA membership status has been updated to {$statusText}."
                : 'Your SHENA member profile details have been updated by the admin team.';

            $notification = new InAppNotificationService();
            $notification->notifyUser((int)$member['user_id'], [
                'subject' => $subject,
                'message' => $message,
                'action_url' => '/member/dashboard',
                'action_text' => 'Open Dashboard',
            ], $_SESSION['user_id'] ?? null);
        } catch (Throwable $e) {
            error_log('Member management notification failed: ' . $e->getMessage());
        }
    }

    /**
     * Suspend Member
     */
    public function suspendMember($id)
    {
        $this->requireAdminAccess();

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $this->memberModel->update($id, ['status' => 'suspended']);
            $_SESSION['success_message'] = 'Member suspended successfully!';
        }

        $this->redirect('/admin/members/view/' . $id);
    }

    /**
     * Payment Management
     */
    public function viewPayment($id)
    {
        $this->requireAdminAccess();
        $payment = $this->paymentModel->getPaymentWithDetails((int)$id);
        if (!$payment) {
            $_SESSION['error'] = 'Payment record not found.';
            $this->redirect('/admin/payments');
            return;
        }
        $this->view('admin.payments', [
            'title'      => 'Payment #' . $id . ' - Admin',
            'payments'   => [$payment],
            'status'     => 'all',
            'member_id'  => null,
            'highlight_id' => (int)$id,
        ]);
    }

    public function payments()
    {
        $this->requireAdminAccess();

        $status = $this->queryString('status', 'all');
        $memberId = isset($_GET['member_id']) ? (int)$_GET['member_id'] : null;
        $filters = [
            'search' => $this->queryString('search'),
            'status' => $this->queryString('status', 'all'),
            'date_from' => $this->queryString('date_from'),
            'date_to' => $this->queryString('date_to'),
            'payment_method' => $this->queryString('payment_method'),
            'payment_type' => $this->queryString('payment_type'),
            'reconciliation_status' => $this->queryString('reconciliation_status'),
        ];
        if ($memberId) {
            $filters['member_id'] = $memberId;
        }
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = max(10, min(100, (int)($_GET['per_page'] ?? 50)));
        $offset = ($page - 1) * $perPage;

        $reconciliationService = new PaymentReconciliationService();
        $reconStats = $reconciliationService->getReconciliationStats();
        $unmatchedPayments = $reconciliationService->getUnmatchedPayments();
        $auditLogs = $reconciliationService->getRecentReconciliationLogs(5);
        $paymentSummary = $this->getAdminPaymentSummary($reconStats ?? []);
        $paymentBreakdownSummary = $this->paymentStatusService->getPaymentBreakdownSummary($filters);
        $isPlatinumLedger = ($filters['payment_type'] ?? '') === 'platinum';
        $totalFilteredPayments = $isPlatinumLedger
            ? $this->paymentModel->getPlatinumAllocationsWithDetailsCount($filters)
            : $this->paymentModel->getAllPaymentsWithDetailsCount($filters);
        $totalPaymentPages = max(1, (int)ceil($totalFilteredPayments / $perPage));
        if ($page > $totalPaymentPages) {
            $page = $totalPaymentPages;
            $offset = ($page - 1) * $perPage;
        }

        $data = [
            'title' => 'Payments - Admin',
            'payments' => $isPlatinumLedger
                ? $this->paymentModel->getPlatinumAllocationsWithDetails($filters, $perPage, $offset)
                : $this->paymentModel->getAllPaymentsWithDetails($filters, $perPage, $offset),
            'status' => $status,
            'member_id' => $memberId,
            'payment_filters' => $filters,
            'payment_pagination' => [
                'current_page' => $page,
                'total_pages' => $totalPaymentPages,
                'per_page' => $perPage,
                'total_items' => $totalFilteredPayments,
            ],
            'paymentSummary' => $paymentSummary,
            'payment_breakdown_summary' => $paymentBreakdownSummary,
            'payment_group_rows' => [],
            'selected_payment_group' => 'all',
            'totalPayments' => $paymentSummary['totalPayments'],
            'monthlyPayments' => $paymentSummary['monthlyPayments'],
            'pendingReconciliation' => $paymentSummary['pendingReconciliation'],
            'recon_stats' => $reconStats ?? [],
            'unmatched_payments' => $unmatchedPayments ?? [],
            'audit_logs' => $auditLogs ?? [],
        ];

        $this->view('admin.payments', $data);
    }

    public function paymentBreakdown()
    {
        $this->requireAdminAccess();

        $group = $this->queryString('group', 'unpaid_current');
        $filters = [
            'search' => $this->queryString('search'),
            'package' => $this->queryString('package', 'all'),
            'payment_method' => $this->queryString('payment_method', 'all'),
            'amount_min' => $this->queryString('amount_min'),
            'amount_max' => $this->queryString('amount_max'),
            'missed_months' => $this->queryString('missed_months'),
        ];
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = max(10, min(100, (int)($_GET['per_page'] ?? 50)));
        $offset = ($page - 1) * $perPage;
        $selectedGroupTotals = $this->paymentStatusService->getPaymentGroupTotals($group, $filters);
        $totalRows = (int)($selectedGroupTotals['count'] ?? 0);
        $totalPages = max(1, (int)ceil($totalRows / $perPage));
        if ($page > $totalPages) {
            $page = $totalPages;
            $offset = ($page - 1) * $perPage;
        }

        $reconciliationService = new PaymentReconciliationService();
        $reconStats = $reconciliationService->getReconciliationStats();
        $paymentSummary = $this->getAdminPaymentSummary($reconStats ?? []);

        $breakdownSummary = $this->paymentStatusService->getPaymentBreakdownSummary($filters);
        if ($group !== '' && $group !== 'all' && isset($breakdownSummary['groups'][$group])) {
            $breakdownSummary['groups'][$group]['count'] = $totalRows;
            $breakdownSummary['groups'][$group]['balance_due'] = (float)($selectedGroupTotals['balance_due'] ?? 0);
        }

        $this->view('admin.payments', [
            'title' => 'Payment Breakdown - Admin',
            'payments' => [],
            'payment_filters' => ['status' => 'all'] + $filters,
            'payment_pagination' => [
                'current_page' => $page,
                'total_pages' => $totalPages,
                'per_page' => $perPage,
                'total_items' => $totalRows,
            ],
            'paymentSummary' => $paymentSummary,
            'payment_breakdown_summary' => $breakdownSummary,
            'payment_group_rows' => $this->paymentStatusService->getMembersByPaymentGroup($group, $filters, $perPage, $offset),
            'selected_payment_group' => $group,
            'totalPayments' => $paymentSummary['totalPayments'],
            'monthlyPayments' => $paymentSummary['monthlyPayments'],
            'pendingReconciliation' => $paymentSummary['pendingReconciliation'],
            'recon_stats' => $reconStats ?? [],
            'unmatched_payments' => $reconciliationService->getUnmatchedPayments(),
            'audit_logs' => $reconciliationService->getRecentReconciliationLogs(5),
        ]);
    }

    private function queryString(string $key, string $default = ''): string
    {
        $value = $_GET[$key] ?? $default;
        if (is_array($value)) {
            return $default;
        }

        return trim((string)$value);
    }

    private function getAdminPaymentSummary(array $reconStats = []): array
    {
        $totalPayments = (float)$this->paymentModel->getTotalRevenue();
        $monthStart = date('Y-m-01 00:00:00');
        $monthEnd = date('Y-m-t 23:59:59');
        $monthlyPayments = (float)$this->paymentModel->getTotalRevenue($monthStart, $monthEnd);

        return [
            'totalPayments' => $totalPayments,
            'monthlyPayments' => $monthlyPayments,
            'pendingReconciliation' => (int)($reconStats['unmatched'] ?? 0),
        ];
    }

    /**
     * Claims Management
     */
    public function claims()
    {
        $this->requireAdminAccess();

        $status = $_GET['status'] ?? 'all';

        $conditions = [];
        if ($status !== 'all') {
            $conditions['status'] = $status;
        }

        // Get all claims
        $allClaims = $this->claimModel->getAllClaimsWithDetails($conditions);

        // Check for cash alternative requests
        $cashAlternativeRequests = [];
        foreach ($allClaims as $claim) {
            if (!empty($claim['cash_alternative_reason']) && $claim['status'] === 'submitted') {
                $cashAlternativeRequests[] = $claim;
            }
        }

        // Calculate statistics and format data
        $pendingClaims = 0;
        $approvedClaims = 0;
        $rejectedClaims = 0;
        $totalClaimAmount = 0;
        $pending_claims = [];
        $completed_claims = [];

        // Format claims data for the view
        foreach ($allClaims as &$claim) {
            // Generate claim number if not exists
            $claim['claim_number'] = 'CLM-' . date('Y') . '-' . str_pad($claim['id'], 4, '0', STR_PAD_LEFT);

            // Format member name
            $claim['member_name'] = $claim['first_name'] . ' ' . $claim['last_name'];

            // Use claim_amount as amount
            $claim['amount'] = $claim['claim_amount'] ?? 0;

            // Format submitted date
            $claim['submitted_date'] = $claim['created_at'];

            // Get package/plan info
            $claim['plan'] = $claim['settlement_type'] ?? 'services';

            // Calculate totals
            $totalClaimAmount += $claim['amount'];

            // Categorize claims
            if ($claim['status'] === 'submitted' || $claim['status'] === 'under_review') {
                $pendingClaims++;
                $pending_claims[] = $claim;
            } elseif ($claim['status'] === 'approved' || $claim['status'] === 'paid') {
                $approvedClaims++;
                $claim['amount_paid'] = $claim['approved_amount'] ?? $claim['amount'];
                $claim['completed_date'] = $claim['approved_at'] ?? $claim['processed_at'];
                $completed_claims[] = $claim;
            } elseif ($claim['status'] === 'rejected') {
                $rejectedClaims++;
            }
        }

        $data = [
            'title' => 'Claims - Admin',
            'claims' => $allClaims,
            'all_claims' => $allClaims,
            'pending_claims' => $pending_claims,
            'completed_claims' => $completed_claims,
            'cash_alternative_requests' => $cashAlternativeRequests,
            'pendingClaims' => $pendingClaims,
            'approvedClaims' => $approvedClaims,
            'rejectedClaims' => $rejectedClaims,
            'totalClaimAmount' => $totalClaimAmount,
            'status' => $status,
            'csrf_token' => $this->generateCsrfToken()
        ];

        $this->view('admin.claims', $data);
    }

    public function submitClaimForMember()
    {
        $this->requireAdminAccess();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('/admin/claims');
            return;
        }

        $_SESSION['claim_form'] = array_filter($_POST, fn($key) => $key !== 'csrf_token', ARRAY_FILTER_USE_KEY);
        try {
            $this->validateCsrf();

            $memberId = (int)($_POST['member_id'] ?? 0);
            $member = $this->memberModel->getMemberById($memberId);
            if (!$member) {
                throw new InvalidArgumentException('Please select a valid member.');
            }

            if (($member['status'] ?? '') !== 'active') {
                throw new InvalidArgumentException('Claims can only be submitted for active members.');
            }

            $requestCashAlternative = isset($_POST['request_cash_alternative']) && $_POST['request_cash_alternative'] === '1';
            $cashAlternativeReason = $requestCashAlternative ? $this->sanitizeInput($_POST['cash_alternative_reason'] ?? '') : '';
            if ($requestCashAlternative && strlen($cashAlternativeReason) < 50) {
                throw new InvalidArgumentException('Cash alternative reason must be at least 50 characters.');
            }

            $deceasedType = $_POST['deceased_type'] ?? 'member';
            if (!in_array($deceasedType, ['member', 'dependent'], true)) {
                throw new InvalidArgumentException('Select a valid deceased type.');
            }
            $beneficiaryId = (int)($_POST['beneficiary_id'] ?? 0);
            if ($deceasedType === 'member' && $beneficiaryId > 0) {
                throw new InvalidArgumentException('A deceased beneficiary requires dependant type.');
            }
            $beneficiary = null;
            if ($beneficiaryId > 0) {
                $beneficiary = $this->db->fetch('SELECT id, full_name, id_number FROM beneficiaries WHERE id=:id AND member_id=:member_id AND is_active=1', ['id'=>$beneficiaryId, 'member_id'=>$memberId]);
                if (!$beneficiary) throw new InvalidArgumentException('Select an active beneficiary belonging to this member.');
            }
            $claimData = [
                'member_id' => $memberId,
                'admin_created' => 1,
                'beneficiary_id' => ((int)($_POST['beneficiary_id'] ?? 0)) > 0 ? (int)$_POST['beneficiary_id'] : null,
                'deceased_type' => $deceasedType,
                'deceased_name' => $this->sanitizeInput($_POST['deceased_name'] ?? ''),
                'deceased_id_number' => $this->sanitizeInput($_POST['deceased_id_number'] ?? ''),
                'date_of_birth' => ($_POST['date_of_birth'] ?? '') ?: null,
                'date_of_death' => $_POST['date_of_death'] ?? '',
                'place_of_death' => $this->sanitizeInput($_POST['place_of_death'] ?? ''),
                'cause_of_death' => $this->sanitizeInput($_POST['cause_of_death'] ?? ''),
                'mortuary_name' => $this->sanitizeInput($_POST['mortuary_name'] ?? ''),
                'mortuary_bill_amount' => (float)($_POST['mortuary_bill_amount'] ?? 0),
                'mortuary_days_count' => (int)($_POST['mortuary_days_count'] ?? 0),
                'service_delivery_type' => $requestCashAlternative ? 'cash_alternative' : 'standard_services',
                'cash_alternative_reason' => $cashAlternativeReason,
                'notes' => $this->sanitizeInput($_POST['notes'] ?? ''),
            ];

            foreach (['deceased_name', 'date_of_death', 'place_of_death', 'cause_of_death', 'mortuary_name'] as $field) {
                if (empty($claimData[$field])) {
                    throw new InvalidArgumentException('Please enter ' . str_replace('_', ' ', $field) . '.');
                }
            }

            if (!preg_match('/^\d+$/', (string)($_POST['mortuary_days_count'] ?? '')) || $claimData['mortuary_days_count'] > 14) {
                throw new InvalidArgumentException('Days in mortuary must be a whole number from 0 to 14.');
            }

            $death = DateTimeImmutable::createFromFormat('!Y-m-d', $claimData['date_of_death']);
            if (!$death || $death->format('Y-m-d') !== $claimData['date_of_death'] || $death > new DateTimeImmutable('today')) throw new InvalidArgumentException('Enter a valid date of death that is not in the future.');
            if (!is_numeric($_POST['mortuary_bill_amount'] ?? '') || $claimData['mortuary_bill_amount'] < 0) throw new InvalidArgumentException('Mortuary bill amount must be zero or more.');
            $claimId = $this->claimModel->submitClaim($claimData);
            unset($_SESSION['claim_form'], $_SESSION['claim_form_error']);
            (new ClaimReceiptService())->notify('funeral', (int)$claimId);

            $_SESSION['success'] = 'Claim CLM-' . date('Y') . '-' . str_pad((string)$claimId, 4, '0', STR_PAD_LEFT) . ' saved. It is now awaiting review.';
        } catch (Throwable $e) {
            error_log('Admin claim submission error: ' . $e->getMessage());
            $_SESSION['claim_form_error'] = $e instanceof InvalidArgumentException ? $e->getMessage() : 'The claim was not saved because of a system error. Your entries are retained. Please contact support if this continues.';
        }

        $this->redirect('/admin/claims');
    }

    /**
     * View Claim Details
     */
    public function viewClaim($id)
    {
        $this->requireAdminAccess();

        $claimId = (int)$id;
        if ($claimId <= 0) {
            $_SESSION['error'] = 'Invalid claim ID.';
            $this->redirect('/admin/claims');
            return;
        }

        $claim = $this->claimModel->getClaimDetails($claimId);
        if (!$claim) {
            $_SESSION['error'] = 'Claim not found.';
            $this->redirect('/admin/claims');
            return;
        }

        $documentModel = new ClaimDocument();
        $documents = $documentModel->getClaimDocuments($claimId);
        $documentStatus = $documentModel->checkClaimDocumentCompleteness($claimId);
        $requiredDocuments = $documentModel->getRequiredDocuments();

        $data = [
            'title' => 'Claim Details - ' . $claimId,
            'claim' => $claim,
            'documents' => $documents,
            'document_status' => $documentStatus,
            'required_documents' => $requiredDocuments
        ];

        $this->view('admin.claim-view', $data);
    }

    /**
     * View Completed Claims
     */
    public function viewCompletedClaims()
    {
        $this->requireAdminAccess();

        $data = [
            'title' => 'Completed Claims - Admin',
            'claims' => $this->claimModel->getAllClaimsWithDetails(['status' => 'completed'])
        ];

        $this->view('admin.claims-completed', $data);
    }

    /**
     * Approve Claim for Standard Services (Default)
     */
    public function approveClaim()
    {
        $this->requireAdminAccess();

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $claimId = $_POST['claim_id'] ?? 0;
            $deliveryDate = $_POST['services_delivery_date'] ?? date('Y-m-d');
            $notes = $_POST['notes'] ?? '';

            if ($claimId) {
                try {
                    $claim = $this->claimModel->find($claimId);
                    if (!$claim) {
                        throw new Exception('Claim not found.');
                    }

                    $member = $this->memberModel->find($claim['member_id']);
                    if (!$member) {
                        throw new Exception('Associated member not found.');
                    }

                    // Validate claim eligibility per policy Section 9
                    if ($member['status'] === 'defaulted') {
                        throw new Exception('Cannot approve claim. Member is in default status.');
                    }

                    if ($member['status'] !== 'active') {
                        throw new Exception('Cannot approve claim. Member must be active.');
                    }

                    // Check maturity period completion
                    if (!empty($member['maturity_ends'])) {
                        $maturityDate = new DateTime($member['maturity_ends']);
                        $today = new DateTime();

                        if ($today < $maturityDate) {
                            throw new Exception('Cannot approve claim. Maturity period not completed.');
                        }
                    }

                    // Approve for standard service delivery
                    $this->claimModel->approveClaimForServices($claimId, $deliveryDate, $notes);
                    $this->sendClaimLifecycleSms($claimId, 'approved_services');

                    // Send notification to member
                    if (class_exists('EmailService')) {
                        try {
                            $emailService = new EmailService();
                            $emailService->sendClaimApprovalEmail($member, $claim);
                        } catch (Exception $e) {
                            error_log('Email notification failed: ' . $e->getMessage());
                        }
                    }

                    $message = 'Claim approved for standard service delivery. Proceed to arrange services.';

                    // Check if AJAX request
                    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) &&
                        strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') {
                        header('Content-Type: application/json');
                        echo json_encode(['success' => true, 'message' => $message]);
                        exit();
                    }

                    $_SESSION['success'] = $message;
                } catch (Exception $e) {
                    error_log('Claim approval error: ' . $e->getMessage());
                    $errorMessage = 'Failed to approve claim: ' . $e->getMessage();

                    // Check if AJAX request
                    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) &&
                        strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') {
                        header('Content-Type: application/json');
                        echo json_encode(['success' => false, 'message' => $errorMessage]);
                        exit();
                    }

                    $_SESSION['error'] = $errorMessage;
                }
            }
        }

        $this->redirect('/admin/claims');
    }

    /**
     * Approve Claim for Cash Alternative (KSH 20,000)
     * Per Policy Section 12: Only in exceptional circumstances
     */
    public function approveClaimCashAlternative()
    {
        $this->requireAdminAccess();

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $claimId = $_POST['claim_id'] ?? 0;
            $reason = $_POST['cash_alternative_reason'] ?? '';
            $requestedBy = $_POST['requested_by'] ?? 'company';

            if ($claimId) {
                try {
                    $claim = $this->claimModel->find($claimId);
                    if (!$claim) {
                        throw new Exception('Claim not found.');
                    }

                    if (strlen($reason) < 20) {
                        throw new Exception('Detailed reason required (minimum 20 characters).');
                    }

                    // Approve for cash alternative
                    $this->claimModel->approveClaimForCashAlternative(
                        $claimId,
                        $reason,
                        $requestedBy,
                        $_SESSION['user_id']
                    );
                    $this->sendClaimLifecycleSms($claimId, 'approved_cash');

                    $message = 'Claim approved for KSH 20,000 cash alternative. Agreement must be signed before payment.';

                    // Check if AJAX request
                    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) &&
                        strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') {
                        header('Content-Type: application/json');
                        echo json_encode(['success' => true, 'message' => $message]);
                        exit();
                    }

                    $_SESSION['success'] = $message;

                } catch (Exception $e) {
                    error_log('Cash alternative approval error: ' . $e->getMessage());
                    $errorMessage = 'Failed to approve cash alternative: ' . $e->getMessage();

                    // Check if AJAX request
                    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) &&
                        strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') {
                        header('Content-Type: application/json');
                        echo json_encode(['success' => false, 'message' => $errorMessage]);
                        exit();
                    }

                    $_SESSION['error'] = $errorMessage;
                }
            }
        }

        $this->redirect('/admin/claims');
    }

    /**
     * Track Service Delivery for Approved Claims
     */
    public function trackServiceDelivery($claimId = null)
    {
        $this->requireAdminAccess();

        if (!$claimId && isset($_GET['claim_id'])) {
            $claimId = (int)$_GET['claim_id'];
        }

        if (!$claimId) {
            $_SESSION['error'] = 'Invalid claim ID.';
            $this->redirect('/admin/claims');
            return;
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            // Update service completion status
            $serviceType = $_POST['service_type'] ?? '';
            $completed = isset($_POST['completed']) ? (bool)$_POST['completed'] : true;
            $serviceNotes = $_POST['service_notes'] ?? '';

            try {
                $checklistModel = new ClaimServiceChecklist();
                $checklistModel->markServiceCompleted($claimId, $serviceType, $_SESSION['user_id'], $serviceNotes);

                // Update main claim table
                $fieldMap = [
                    'mortuary_bill' => 'mortuary_bill_settled',
                    'body_dressing' => 'body_dressing_completed',
                    'coffin' => 'coffin_delivered',
                    'transportation' => 'transportation_arranged',
                    'equipment' => 'equipment_delivered'
                ];

                if (isset($fieldMap[$serviceType])) {
                    $this->claimModel->updateServiceDeliveryStatus($claimId, $fieldMap[$serviceType], $completed);
                }

                $_SESSION['success'] = 'Service delivery status updated.';

                // Send notification to member (email + SMS) about checklist update
                try {
                    $claimDetails = $this->claimModel->getClaimDetails($claimId);

                    $memberEmail = $claimDetails['email'] ?? null;
                    $memberPhone = $claimDetails['phone'] ?? null;
                    $memberName = trim(($claimDetails['first_name'] ?? '') . ' ' . ($claimDetails['last_name'] ?? '')) ?: ($claimDetails['member_name'] ?? 'Member');

                    $serviceLabels = [
                        'mortuary_bill' => 'Mortuary bill settlement',
                        'body_dressing' => 'Body dressing',
                        'coffin' => 'Coffin delivery',
                        'transportation' => 'Transportation arrangement',
                        'equipment' => 'Equipment delivery'
                    ];

                    $serviceLabel = $serviceLabels[$serviceType] ?? $serviceType;

                    $adminName = $_SESSION['user_name'] ?? 'Admin';
                    $claimRef = 'CLM-' . date('Y') . '-' . str_pad($claimId, 4, '0', STR_PAD_LEFT);

                    $emailData = [
                        'status' => 'service completed',
                        'name' => $memberName,
                        'claim_id' => $claimId,
                        'notes' => "{$serviceLabel} completed by {$adminName}. {$serviceNotes}",
                    ];

                    if ($memberEmail && class_exists('EmailService')) {
                        try {
                            $emailService = new EmailService();
                            $emailService->sendClaimStatusUpdateEmail($memberEmail, $emailData);
                        } catch (Exception $e) {
                            error_log('Failed sending claim checklist email: ' . $e->getMessage());
                        }
                    }

                    if ($memberPhone && class_exists('SmsService')) {
                        try {
                            $smsService = new SmsService();
                            $smsMessage = "Claim Update: {$serviceLabel} completed for {$claimRef}. Notes: {$serviceNotes}. - Shena Companion";
                            $smsService->sendCustomMessage($memberPhone, $smsMessage, $claimDetails['member_number'] ?? null);
                        } catch (Exception $e) {
                            error_log('Failed sending claim checklist SMS: ' . $e->getMessage());
                        }
                    }

                    // Create in-app notification for the member
                    try {
                        $memberId = $claimDetails['member_id'] ?? null;
                        $userId = null;

                        if ($memberId && isset($this->memberModel)) {
                            $member = $this->memberModel->find($memberId);
                            if ($member && isset($member['user_id'])) {
                                $userId = (int)$member['user_id'];
                            }
                        }

                        if ($userId && class_exists('InAppNotificationService')) {
                            $inApp = new InAppNotificationService();
                            $payload = [
                                'subject' => "{$serviceLabel} completed",
                                'message' => "{$serviceLabel} has been completed for claim {$claimRef}. {$serviceNotes}",
                                'action_url' => '/claims/view/' . $claimId,
                                'action_text' => 'View claim'
                            ];

                            try {
                                $inApp->notifyUser($userId, $payload, $_SESSION['user_id'] ?? null);
                            } catch (Exception $e) {
                                error_log('Failed to create in-app notification: ' . $e->getMessage());
                            }
                        }
                    } catch (Exception $e) {
                        error_log('In-app notification error: ' . $e->getMessage());
                    }
                } catch (Exception $e) {
                    error_log('Notification error after checklist update: ' . $e->getMessage());
                }

            } catch (Exception $e) {
                error_log('Service tracking error: ' . $e->getMessage());
                $_SESSION['error'] = $this->friendlyErrorMessage($e, 'Failed to update service status.');
            }

            $this->redirect('/admin/claims/track/' . $claimId);
            return;
        }

        // Load claim and service checklist
        $claim = $this->claimModel->getClaimDetails($claimId);
        if (!$claim) {
            $_SESSION['error'] = 'Claim not found.';
            $this->redirect('/admin/claims');
            return;
        }

        $checklistModel = new ClaimServiceChecklist();
        $this->generateCsrfToken();
        $checklist = $checklistModel->getClaimChecklist($claimId);
        $completionPercentage = $checklistModel->getCompletionPercentage($claimId);

        $data = [
            'title' => 'Track Service Delivery - Claim #' . $claimId,
            'claim' => $claim,
            'checklist' => $checklist,
            'completion_percentage' => $completionPercentage
        ];

        $this->view('admin.claims-track-services', $data);
    }

    /**
     * Complete Claim After All Services Delivered
     */
    public function completeClaim()
    {
        $this->requireAdminAccess();

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $claimId = $_POST['claim_id'] ?? 0;
            $completionNotes = $_POST['completion_notes'] ?? '';

            if ($claimId) {
                try {
                    $this->claimModel->completeClaim($claimId, $completionNotes);
                    $this->sendClaimLifecycleSms($claimId, 'completed');
                    $_SESSION['success'] = 'Claim marked as completed successfully.';
                } catch (Exception $e) {
                    error_log('Complete claim error: ' . $e->getMessage());
                    $_SESSION['error'] = $this->friendlyErrorMessage($e, 'Failed to complete claim.');
                }
            }
        }

        $this->redirect('/admin/claims');
    }

    /**
     * Reject Claim
     */
    public function rejectClaim()
    {
        $this->requireAdminAccess();

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $claimId = $_POST['claim_id'] ?? 0;
            $reason = $_POST['reason'] ?? '';

            if ($claimId && $this->claimModel->rejectClaim($claimId, $reason)) {
                $this->sendClaimLifecycleSms($claimId, 'rejected', $reason);
                $_SESSION['success'] = 'Claim rejected successfully!';
            } else {
                $_SESSION['error'] = 'Failed to reject claim.';
            }
        }

        header('Location: /admin/claims');
        exit();
    }

    private function sendClaimAcknowledgementSms(array $member, int $claimId, array $claimData): void
    {
        $phone = $member['phone'] ?? null;
        if (!$phone || !class_exists('SmsService')) {
            return;
        }

        try {
            $memberName = trim(($member['first_name'] ?? '') . ' ' . ($member['last_name'] ?? '')) ?: 'Member';
            $claimRef = 'CLM-' . date('Y') . '-' . str_pad($claimId, 4, '0', STR_PAD_LEFT);
            $deceasedName = $claimData['deceased_name'] ?? 'your loved one';
            $message = "Dear {$memberName}, SHENA has received your claim {$claimRef} for {$deceasedName}. "
                . "We acknowledge your loss and stand with you in this difficult time. Our team will contact you with the next steps. - Shena Companion";

            $smsService = new SmsService();
            $smsService->sendSms($phone, $message);
        } catch (Throwable $e) {
            error_log('Claim acknowledgement SMS failed: ' . $e->getMessage());
        }
    }

    private function processAdminClaimDocumentUploads(int $claimId): void
    {
        $claimDocumentModel = new ClaimDocument();
        $documentFields = [
            'id_copy' => 'ID/Birth Certificate Copy',
            'chief_letter' => 'Chief Letter',
            'mortuary_invoice' => 'Mortuary Invoice',
            'death_certificate' => 'Death Certificate',
        ];

        require_once __DIR__ . '/../helpers/functions.php';

        foreach ($documentFields as $inputName => $label) {
            if (!isset($_FILES[$inputName]) || $_FILES[$inputName]['error'] === UPLOAD_ERR_NO_FILE) {
                continue;
            }

            $uploadResult = uploadFile($_FILES[$inputName], 'claims/' . $claimId);
            if ($uploadResult === false) {
                error_log("Claim {$claimId} filed without {$label}: upload failed and can be completed later.");
                continue;
            }

            $claimDocumentModel->addDocument([
                'claim_id' => $claimId,
                'document_type' => $inputName,
                'file_name' => $uploadResult['file_name'],
                'file_path' => $uploadResult['file_path'],
                'file_size' => $uploadResult['file_size'],
                'mime_type' => $uploadResult['mime_type'],
                'uploaded_by' => $_SESSION['user_id'] ?? null,
            ]);
        }
    }

    private function sendClaimLifecycleSms(int $claimId, string $status, string $notes = ''): void
    {
        if (!class_exists('SmsService')) {
            return;
        }

        try {
            $claimDetails = $this->claimModel->getClaimDetails($claimId);
            if (!$claimDetails || empty($claimDetails['phone'])) {
                return;
            }

            $claimRef = 'CLM-' . date('Y') . '-' . str_pad($claimId, 4, '0', STR_PAD_LEFT);
            if ($status === 'approved_services') {
                $message = "Your funeral claim {$claimRef} has been approved. A SHENA team member will contact you to arrange the approved funeral services. Please keep your phone available.";
            } elseif ($status === 'approved_cash') {
                $message = "Your funeral claim {$claimRef} has been approved for the KES 20,000 cash alternative. The next step is to review and sign the agreement before payment. SHENA will contact you to arrange this.";
            } elseif ($status === 'completed') {
                $isCashAlternative = ($claimDetails['service_delivery_type'] ?? '') === 'cash_alternative'
                    || ($claimDetails['settlement_type'] ?? '') === 'cash';
                $message = $isCashAlternative
                    ? "Your funeral claim {$claimRef} is complete, and the KES 20,000 cash alternative has been recorded as paid. If you have not received it, please contact SHENA."
                    : "Your funeral claim {$claimRef} is complete. All approved funeral services have been recorded as delivered. If anything remains unresolved, please contact SHENA.";
            } else {
                $statusText = ucwords(str_replace('_', ' ', $status));
                $message = "Claim Update: Your claim {$claimRef} has been {$statusText}.";
                if ($notes !== '') {
                    $message .= " Notes: " . trim($notes);
                }
                $message .= " Please check your dashboard or contact SHENA for assistance.";
            }

            $smsService = new SmsService();
            $smsService->sendSms($claimDetails['phone'], $message . " - Shena Companion");
        } catch (Throwable $e) {
            error_log('Claim lifecycle SMS failed: ' . $e->getMessage());
        }
    }

    /**
     * Reports & Analytics
     */
    public function reports()
    {
        $this->requireAdminAccess();

        $reportType = $_GET['report_type'] ?? 'overview';
        $startDate = $_GET['date_from'] ?? date('Y-m-01');
        $endDate = $_GET['date_to'] ?? date('Y-m-d');
        $hasExplicitPeriod = isset($_GET['date_from'], $_GET['date_to'])
            && $this->isValidReportDate((string)$_GET['date_from'])
            && $this->isValidReportDate((string)$_GET['date_to']);
        $reportService = new ReportService();
        $payload = $reportService->getReportPayload($reportType, $startDate, $endDate, $_GET);

        $data = [
            'title' => 'Reports - Admin',
            'reportType' => $reportType,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'hasExplicitPeriod' => $hasExplicitPeriod,
            'payload' => $payload,
            'availableReports' => $payload['available_reports'] ?? [],
            'previewRows' => $payload['tables'][0]['rows'] ?? [],
            'previewHeaders' => $payload['tables'][0]['headers'] ?? [],
            'metrics' => $payload['metrics'] ?? [],
        ];

        $this->view('admin.reports', $data);
    }

    /**
     * Export reports (PDF)
     */
    public function exportReport()
    {
        $this->requireAdminAccess();

        $type = $_GET['type'] ?? ($_GET['report_type'] ?? 'overview');
        $hasDateFrom = isset($_GET['date_from']) && $_GET['date_from'] !== '';
        $hasDateTo = isset($_GET['date_to']) && $_GET['date_to'] !== '';
        if ($hasDateFrom xor $hasDateTo) {
            http_response_code(422);
            echo 'Select both the start date and end date before exporting.';
            return;
        }

        $dateFrom = $hasDateFrom ? (string)$_GET['date_from'] : '1900-01-01';
        $dateTo = $hasDateTo ? (string)$_GET['date_to'] : date('Y-m-d');
        if (!$this->isValidReportDate($dateFrom) || !$this->isValidReportDate($dateTo) || $dateFrom > $dateTo) {
            http_response_code(422);
            echo 'Select a valid reporting period before exporting.';
            return;
        }
        $format = strtolower($_GET['format'] ?? 'pdf');
        set_time_limit(120);

        $reportService = new ReportService();

        if ($type === 'member_payments') {
            $memberId = $_GET['member_id'] ?? null;
            if (!$memberId) {
                http_response_code(400);
                echo 'Missing member_id.';
                return;
            }
            $payload = $reportService->getMemberStatementPayload((int)$memberId, $dateFrom, $dateTo, [
                'prepared_for' => 'Admin',
                'title' => 'Member Payment Statement',
            ]);
        } else {
            $payload = $reportService->getExportPayload($type, $dateFrom, $dateTo, $_GET);
        }

        if ($this->queryParam('format') === 'csv') {
            $this->streamCsvReport($payload, $type . '-report-' . date('Ymd_His') . '.csv');
            return;
        }

        if ($this->queryParam('format') === 'excel' || $format === 'xls') {
            $this->streamExcelReport($payload, $type . '-report-' . date('Ymd_His') . '.xls');
            return;
        }

        $html = ReportDocumentTemplate::render($payload);
        $this->streamPdf($html, ($payload['pdf_filename'] ?? $type . '-report-' . date('Ymd_His') . '.pdf'));
    }

    private function streamCsvReport(array $payload, string $filename)
    {
        $table = $payload['tables'][0] ?? ['headers' => [], 'rows' => []];

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');

        $output = fopen('php://output', 'w');
        fwrite($output, "\xEF\xBB\xBF");
        fputcsv($output, ['Report', $payload['title'] ?? 'SHENA Report'], ',', '"', '\\', "\r\n");
        if (!empty($payload['subtitle'])) {
            fputcsv($output, ['Description', $payload['subtitle']], ',', '"', '\\', "\r\n");
        }
        fputcsv($output, ['Generated', $payload['generated_at'] ?? date('Y-m-d H:i')], ',', '"', '\\', "\r\n");
        if (!empty($payload['date_range'])) {
            fputcsv($output, ['Period', $payload['date_range']], ',', '"', '\\', "\r\n");
        }
        fputcsv($output, [], ',', '"', '\\', "\r\n");
        fputcsv($output, $table['headers'] ?? [], ',', '"', '\\', "\r\n");

        $headers = $table['headers'] ?? [];
        foreach (($table['rows'] ?? []) as $row) {
            $formattedRow = [];
            foreach ($row as $index => $value) {
                $header = (string)($headers[$index] ?? '');
                $formattedRow[] = $this->isSpreadsheetIdentifierHeader($header)
                    ? $this->formatCsvIdentifier($value)
                    : $value;
            }
            fputcsv($output, $formattedRow, ',', '"', '\\', "\r\n");
        }

        fclose($output);
        exit;
    }

    private function streamExcelReport(array $payload, string $filename)
    {
        header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Pragma: no-cache');
        header('Expires: 0');

        $tables = $payload['tables'] ?? [];

        echo "\xEF\xBB\xBF";
        ?>
<!doctype html>
<html xmlns:x="urn:schemas-microsoft-com:office:excel">
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: Calibri, Arial, sans-serif; color: #111827; font-size: 11pt; }
        table { border-collapse: collapse; }
        table.data { width: 100%; }
        table.data th { background: #E5E7EB; color: #111827; border: 1px solid #9CA3AF; padding: 5px 7px; text-align: left; font-weight: 700; }
        table.data td { border: 1px solid #D1D5DB; padding: 4px 7px; mso-number-format: "\@"; }
    </style>
</head>
<body>
    <?php foreach ($tables as $table): ?>
        <table class="data">
            <thead>
                <tr>
                    <?php foreach (($table['headers'] ?? []) as $header): ?>
                        <th><?php echo htmlspecialchars((string)$header, ENT_QUOTES); ?></th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach (($table['rows'] ?? []) as $row): ?>
                    <tr>
                        <?php foreach ($row as $index => $value): ?>
                            <?php $header = (string)(($table['headers'] ?? [])[$index] ?? ''); ?>
                            <?php if ($this->isSpreadsheetIdentifierHeader($header)): ?>
                                <td x:str style="mso-number-format:'\@';"><?php echo htmlspecialchars((string)$value, ENT_QUOTES); ?></td>
                            <?php else: ?>
                                <td><?php echo htmlspecialchars((string)$value, ENT_QUOTES); ?></td>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                <?php if (empty($table['rows'])): ?>
                    <tr><td colspan="<?php echo max(1, count($table['headers'] ?? [])); ?>">No records found.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    <?php endforeach; ?>
</body>
</html>
        <?php
        exit;
    }

    private function queryParam(string $key, $default = null)
    {
        return $_GET[$key] ?? $default;
    }

    private function isValidReportDate(string $date): bool
    {
        $parsed = DateTime::createFromFormat('Y-m-d', $date);
        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }

    private function isSpreadsheetIdentifierHeader(string $header): bool
    {
        return (bool)preg_match('/(?:phone|mobile|member\\s*(?:no\\.?|number)|national\\s*id|reference|receipt|transaction\\s*id)/i', $header);
    }

    private function formatCsvIdentifier($value): string
    {
        $value = (string)$value;
        if ($value === '') {
            return '';
        }

        return '="' . str_replace('"', '""', $value) . '"';
    }

    private function renderPdfView($template, $data = [])
    {
        $templatePath = VIEWS_PATH . '/' . str_replace('.', '/', $template) . '.php';
        if (!file_exists($templatePath)) {
            throw new Exception("Template {$template} not found");
        }

        extract($data);
        ob_start();
        include $templatePath;
        return ob_get_clean();
    }

    private function streamPdf($html, $filename)
    {
        $autoloadPath = ROOT_PATH . '/vendor/autoload.php';
        if (!file_exists($autoloadPath)) {
            http_response_code(500);
            echo 'PDF library not installed.';
            return;
        }

        require_once $autoloadPath;

        $dompdf = new \Dompdf\Dompdf([
            'isRemoteEnabled' => true,
            'isHtml5ParserEnabled' => true
        ]);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();
        $dompdf->stream($filename, ['Attachment' => true]);
        exit;
    }

    /**
     * Communications Center with SMS Campaigns
     */
    public function communications()
    {
        $this->requireAdminAccess();

        // Load BulkSmsService for campaign management
        require_once __DIR__ . '/../services/BulkSmsService.php';
        $bulkSmsService = new BulkSmsService();

        $type = $_GET['type'] ?? 'all';
        $status = $_GET['status'] ?? 'all';

        // Get campaigns
        $filters = [
            'status' => $_GET['campaign_status'] ?? '',
            'date_from' => $_GET['date_from'] ?? '',
            'date_to' => $_GET['date_to'] ?? ''
        ];
        $campaigns = $bulkSmsService->getAllCampaigns($filters);

        // Get queue items
        $queue_items = $bulkSmsService->getQueueItems(50);

        // Get templates
        $templates = $bulkSmsService->getTemplates();

        // Get statistics
        $stats = [
            'active_campaigns' => $bulkSmsService->getActiveCampaignCount(),
            'sent_today' => $bulkSmsService->getSentCountToday(),
            'queue_pending' => $bulkSmsService->getQueuePendingCount(),
            'sms_credits' => $bulkSmsService->getSmsCredits()
        ];

        $data = [
            'title' => 'Communications - Admin',
            'type' => $type,
            'status' => $status,
            'communications' => $this->getRecentCommunications($type, $status),
            'campaigns' => $campaigns,
            'queue_items' => $queue_items,
            'templates' => $templates,
            'stats' => $stats
        ];

        $this->view('admin.sms-campaigns', $data);
    }

    /**
     * System Notifications Page
     */
    public function notifications()
    {
        $this->requireAdminAccess();

        $notifications = $this->getAdminNotifications($_SESSION['user_id'], [
            'category' => $_GET['category'] ?? 'all',
            'type' => $_GET['type'] ?? 'all',
            'date' => $_GET['date'] ?? 'all'
        ]);

        $data = [
            'title' => 'System Notifications - Admin',
            'notifications' => $notifications,
            'csrf_token' => $this->generateCsrfToken()
        ];

        $this->view('admin.notifications', $data);
    }

    private function getAdminNotifications($userId, array $filters = [])
    {
        $stmt = $this->db->getConnection()->prepare('
            SELECT cr.id AS notification_id,
                   cr.status,
                   cr.read_at,
                   cr.sent_at,
                   c.subject,
                   c.message,
                   c.type,
                   c.created_at,
                   u.first_name,
                   u.last_name
            FROM communication_recipients cr
            INNER JOIN communications c ON c.id = cr.communication_id
            LEFT JOIN users u ON c.sender_id = u.id
            WHERE cr.user_id = :user_id
            ORDER BY COALESCE(cr.sent_at, c.sent_at, c.created_at) DESC
            LIMIT 100
        ');
        $stmt->execute([':user_id' => $userId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $notifications = [];
        foreach ($rows as $row) {
            $title = $row['subject'] ?: 'Notification';
            $message = $row['message'] ?: '';
            $meta = $this->inferAdminNotificationCategory($title, $message);
            $timestamp = $row['sent_at'] ?? $row['created_at'] ?? 'now';
            $senderName = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
            $isRead = !empty($row['read_at']) || ($row['status'] ?? '') === 'read';

            $notifications[] = [
                'id' => (int)$row['notification_id'],
                'title' => $title,
                'message' => $message,
                'type' => $meta['type'],
                'icon' => $meta['icon'],
                'time' => $this->formatTimeAgo($timestamp),
                'recipient' => $senderName !== '' ? $senderName : 'System',
                'category' => $meta['category_label'],
                'category_key' => $meta['category_key'],
                'created_at' => $timestamp,
                'read' => $isRead,
                'action_url' => $meta['action_url'],
                'action_text' => $meta['action_text']
            ];
        }

        return $this->filterAdminNotifications($notifications, $filters);
    }

    private function filterAdminNotifications(array $notifications, array $filters)
    {
        $category = strtolower($filters['category'] ?? 'all');
        $type = strtolower($filters['type'] ?? 'all');
        $date = strtolower($filters['date'] ?? 'all');

        return array_values(array_filter($notifications, function ($notification) use ($category, $type, $date) {
            if ($category !== 'all' && strtolower($notification['category_key'] ?? '') !== $category) {
                return false;
            }

            if ($type !== 'all' && strtolower($notification['type'] ?? '') !== $type) {
                return false;
            }

            if ($date === 'all') {
                return true;
            }

            $timestamp = strtotime($notification['created_at'] ?? 'now');
            $now = time();

            if ($date === 'today') {
                return date('Y-m-d', $timestamp) === date('Y-m-d', $now);
            }

            if ($date === 'week') {
                return $timestamp >= strtotime('-7 days', $now);
            }

            if ($date === 'month') {
                return $timestamp >= strtotime('-30 days', $now);
            }

            return true;
        }));
    }

    private function inferAdminNotificationCategory($title, $message)
    {
        $haystack = strtolower($title . ' ' . $message);

        if (preg_match('/claim|burial|mortuary/', $haystack)) {
            return [
                'category_key' => 'claims',
                'category_label' => 'Claims',
                'type' => 'warning',
                'icon' => 'file-medical',
                'action_url' => '/admin/claims',
                'action_text' => 'Review claims'
            ];
        }

        if (preg_match('/upgrade|plan change/', $haystack)) {
            return [
                'category_key' => 'upgrades',
                'category_label' => 'Upgrades',
                'type' => 'info',
                'icon' => 'level-up-alt',
                'action_url' => '/admin/plan-upgrades',
                'action_text' => 'Review upgrades'
            ];
        }

        if (preg_match('/commission|payout|cashout/', $haystack)) {
            return [
                'category_key' => 'commissions',
                'category_label' => 'Commissions',
                'type' => 'warning',
                'icon' => 'money-bill-wave',
                'action_url' => '/admin/commissions',
                'action_text' => 'Review commissions'
            ];
        }

        if (preg_match('/payment|mpesa|contribution|invoice|receipt/', $haystack)) {
            return [
                'category_key' => 'payment',
                'category_label' => 'Payment',
                'type' => 'success',
                'icon' => 'money-bill-wave',
                'action_url' => '/admin/payments',
                'action_text' => 'Review payments'
            ];
        }

        if (preg_match('/member|registration|activation/', $haystack)) {
            return [
                'category_key' => 'membership',
                'category_label' => 'Membership',
                'type' => 'success',
                'icon' => 'user-plus',
                'action_url' => '/admin/members',
                'action_text' => 'View members'
            ];
        }

        if (preg_match('/sms/', $haystack)) {
            return [
                'category_key' => 'sms',
                'category_label' => 'SMS',
                'type' => 'info',
                'icon' => 'sms',
                'action_url' => '/admin/communications',
                'action_text' => 'Open communications'
            ];
        }

        if (preg_match('/email/', $haystack)) {
            return [
                'category_key' => 'email',
                'category_label' => 'Email',
                'type' => 'info',
                'icon' => 'envelope',
                'action_url' => '/admin/communications',
                'action_text' => 'Open communications'
            ];
        }

        return [
            'category_key' => 'system',
            'category_label' => 'System',
            'type' => 'info',
            'icon' => 'bell',
            'action_url' => '/admin/notifications',
            'action_text' => 'View details'
        ];
    }

    /**
     * Mark notification as read (admin)
     */
    public function markNotificationAsRead()
    {
        $this->requireAdminAccess();

        try {
            $this->validateCsrf();
            $id = (int)($_POST['id'] ?? 0);

            if ($id <= 0) {
                $this->json(['success' => false, 'message' => 'Invalid notification.'], 400);
            }

            $stmt = $this->db->getConnection()->prepare('
                UPDATE communication_recipients
                SET status = "read", read_at = NOW()
                WHERE id = :id AND user_id = :user_id
            ');
            $stmt->execute([
                ':id' => $id,
                ':user_id' => $_SESSION['user_id']
            ]);

            $this->json(['success' => true]);
        } catch (Exception $e) {
            $this->json(['success' => false, 'message' => 'Failed to mark notification as read.'], 500);
        }
    }

    /**
     * Mark all notifications as read (admin)
     */
    public function markAllNotificationsAsRead()
    {
        $this->requireAdminAccess();

        try {
            $this->validateCsrf();

            $stmt = $this->db->getConnection()->prepare('
                UPDATE communication_recipients
                SET status = "read", read_at = NOW()
                WHERE user_id = :user_id AND status <> "read"
            ');
            $stmt->execute([':user_id' => $_SESSION['user_id']]);

            $this->json(['success' => true]);
        } catch (Exception $e) {
            $this->json(['success' => false, 'message' => 'Failed to mark notifications as read.'], 500);
        }
    }

    private function formatTimeAgo($datetime)
    {
        try {
            $date = new DateTime($datetime);
            $now = new DateTime();
            $diff = $now->diff($date);

            if ($diff->y > 0) {
                return $diff->y . ' year' . ($diff->y > 1 ? 's' : '') . ' ago';
            }
            if ($diff->m > 0) {
                return $diff->m . ' month' . ($diff->m > 1 ? 's' : '') . ' ago';
            }
            if ($diff->d > 0) {
                return $diff->d . ' day' . ($diff->d > 1 ? 's' : '') . ' ago';
            }
            if ($diff->h > 0) {
                return $diff->h . ' hour' . ($diff->h > 1 ? 's' : '') . ' ago';
            }
            if ($diff->i > 0) {
                return $diff->i . ' minute' . ($diff->i > 1 ? 's' : '') . ' ago';
            }

            return 'Just now';
        } catch (Exception $e) {
            return 'Just now';
        }
    }

    /**
     * Send Email to Members
     */
    public function sendEmail()
    {
        $this->requireAdminAccess();

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $recipientType = $_POST['recipient_type'] ?? $_POST['recipients'] ?? '';
            $subject = htmlspecialchars(strip_tags($_POST['subject'] ?? ''), ENT_QUOTES);
            $message = htmlspecialchars(strip_tags($_POST['message'] ?? ''), ENT_QUOTES);

            if ($subject && $message && $recipientType) {
                // Get recipient list based on selection
                $memberList = $this->getRecipientList($recipientType);

                if (!empty($memberList)) {
                    // Log communication attempt
                    $this->logCommunication('email', $recipientType, $subject, $message, count($memberList));

                    $_SESSION['success'] = 'Email sent to ' . count($memberList) . ' members successfully!';
                } else {
                    $_SESSION['error'] = 'No recipients found for the selected criteria.';
                }
            } else {
                $_SESSION['error'] = 'Please fill in all required fields.';
            }
        }

        header('Location: /admin/communications');
        exit();
    }

    /**
     * Send SMS to Members
     */
    public function sendSMS()
    {
        $this->requireAdminAccess();

        header('Content-Type: application/json');

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo json_encode(['success' => false, 'message' => 'Invalid request method.']);
            exit();
        }

        $recipients = $_POST['recipients'] ?? '';
        $message = $_POST['message'] ?? '';

        if (!$message || !$recipients || strlen($message) > 160) {
            echo json_encode(['success' => false, 'message' => 'Please provide a valid message (max 160 characters).']);
            exit();
        }

        $memberList = $this->getRecipientList($recipients);

        if (empty($memberList)) {
            echo json_encode(['success' => false, 'message' => 'No recipients found for the selected criteria.']);
            exit();
        }

        require_once __DIR__ . '/../services/BulkSmsService.php';
        $pdo = Database::getInstance()->getConnection();
        $queueStmt = $pdo->prepare("
            INSERT INTO sms_queue (phone_number, message, priority, status, user_id, created_at)
            VALUES (?, ?, 'normal', 'pending', ?, NOW())
        ");

        $queued = 0;
        foreach ($memberList as $member) {
            $phone = $member['phone'] ?? $member['user_phone'] ?? '';
            if (!$phone) {
                continue;
            }
            $queueStmt->execute([$phone, $message, $member['user_id'] ?? null]);
            $queued++;
        }

        if ($queued < 1) {
            echo json_encode(['success' => false, 'message' => 'No recipients with phone numbers were found.']);
            exit();
        }

        $queueResult = (new BulkSmsService())->processQueue(min($queued, 100));
        $this->logCommunication('sms', $recipients, 'SMS Message', $message, $queued, 'draft');

        echo json_encode([
            'success' => true,
            'message' => 'SMS queued and submitted for ' . (int)($queueResult['submitted_count'] ?? $queueResult['sent_count'] ?? 0) . ' member(s). Delivery confirmation will update through SMS delivery sync.',
            'queued_count' => $queued,
            'submitted_count' => (int)($queueResult['submitted_count'] ?? $queueResult['sent_count'] ?? 0),
            'failed_count' => (int)($queueResult['failed_count'] ?? 0),
        ]);
        exit();
    }

    /**
     * Get recipient list based on criteria
     */
    private function getRecipientList($criteria)
    {
        try {
            switch ($criteria) {
                case 'all':
                    return $this->memberModel->getAllMembers();
                case 'active':
                    return $this->memberModel->getActiveMembersList();
                case 'inactive':
                    return $this->memberModel->getInactiveMembersList();
                case 'recent':
                    return $this->memberModel->getRecentMembers(30);
                default:
                    return [];
            }
        } catch (Exception $e) {
            error_log('Failed to get recipient list: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Log communication attempt
     */
    private function logCommunication($type, $recipients, $subject, $message, $count, $status = 'sent')
    {
        try {
            $db = Database::getInstance();
            // communications table schema:
            // sender_id, recipient_id (optional), recipient_type, recipient_criteria (JSON),
            // subject, message, type, status, sent_at
            $sentAtSql = $status === 'sent' ? 'NOW()' : 'NULL';
            $query = "INSERT INTO communications
                      (sender_id, recipient_id, recipient_type, recipient_criteria, subject, message, type, status, sent_at)
                      VALUES
                      (:sender_id, NULL, :recipient_type, :recipient_criteria, :subject, :message, :type, :status, {$sentAtSql})";

            $criteria = [
                'criteria' => $recipients,
                'estimated_recipient_count' => $count
            ];

            $db->execute($query, [
                'sender_id' => $_SESSION['user_id'] ?? null,
                'recipient_type' => $recipients,
                'recipient_criteria' => json_encode($criteria),
                'subject' => $subject,
                'message' => $message,
                'type' => $type,
                'status' => $status
            ]);
        } catch (Exception $e) {
            error_log('Failed to log communication: ' . $e->getMessage());
        }
    }

    /**
     * Get recent communications
     */
    private function getRecentCommunications($type = 'all', $status = 'all')
    {
        try {
            $db = Database::getInstance();
            $query = "SELECT * FROM communications WHERE 1=1";
            $params = [];

            if ($type !== 'all') {
                $query .= " AND type = ?";
                $params[] = $type;
            }

            if ($status !== 'all') {
                $query .= " AND status = ?";
                $params[] = $status;
            }

            $query .= " ORDER BY sent_at DESC LIMIT 50";

            $result = $db->query($query, $params);
            return $result ? $result->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (Exception $e) {
            error_log('Failed to fetch communications: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Settings Management
     */
    /**
     * Settings Management
     */
    public function settings()
    {
        $this->requireAdminAccess();

        $settingsService = new SettingsService();
        $dbSettings = $settingsService->getAll();

        // Merge DB settings with defaults or constants if not in DB
        $settings = array_merge([
            'app_name' => defined('APP_NAME') ? APP_NAME : 'Shena Companion',
            'registration_fee' => 200,
            'reactivation_fee' => 100,
            'grace_period_under_80' => 4,
            'grace_period_80_and_above' => 5,
            'maturation_period_under_80' => 4, // Align logic naming
            'maturation_period_80_and_above' => 5,
            'agent_contribution_commission_enabled' => 0, // OFF unless an administrator enables it
            'agent_registration_commission_amount' => 200,
        ], $dbSettings);

        // Ensure values are present via lookup if keys differ
        // Note: system_settings keys should be lower_snake_case
        if (!isset($settings['registration_fee'])) $settings['registration_fee'] = get_system_setting('registration_fee', 200);
        if (!isset($settings['reactivation_fee'])) $settings['reactivation_fee'] = get_system_setting('reactivation_fee', 100);

        // Generate CSRF token if not exists
        if (!isset($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        $data = [
            'title' => 'Settings - Admin',
            'settings' => $settings
        ];

        $this->view('admin.settings', $data);
    }

    /**
     * Update Settings
     */
    public function updateSettings()
    {
        $this->requireAdminAccess();

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            try {
                // Validate CSRF token
                if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
                    throw new Exception("Invalid CSRF token");
                }

                $settingsService = new SettingsService();
                // Agent commission controls (validated; only submitted fields are changed)
                require_once __DIR__ . '/../services/CommissionPolicy.php';
                $commissionInput = CommissionPolicy::validateSettingsInput($_POST);
                if (!$commissionInput['ok']) {
                    $_SESSION['error'] = $commissionInput['error'];
                    $this->redirect('/admin/settings');
                    return;
                }
                $adminId = $_SESSION['user_id'] ?? null;
                foreach ($commissionInput['values'] as $commissionKey => $commissionValue) {
                    $before = $settingsService->get($commissionKey, null);
                    if ((string)$before !== (string)$commissionValue) {
                        $settingsService->set($commissionKey, $commissionValue, 'Agent commission control', $adminId);
                        error_log("Admin #{$adminId} changed {$commissionKey}: " . var_export($before, true) . ' -> ' . var_export($commissionValue, true));
                    }
                }
                $editableSettings = [
                    'registration_fee',
                    'reactivation_fee',
                    'grace_period_under_80',
                    'grace_period_80_and_above',
                    'app_name',
                    'admin_email'
                ];

                foreach ($editableSettings as $key) {
                    if (isset($_POST[$key])) {
                        $settingsService->set($key, $_POST[$key]);
                    }
                }

                $_SESSION['success'] = 'Settings updated successfully to database!';

            } catch (Exception $e) {
                $_SESSION['error'] = $this->friendlyErrorMessage($e, 'Error updating settings.');
            }
        }

        $this->redirect('/admin/settings');
    }

    /**
     * M-Pesa Configuration Page
     */
    public function viewMpesaConfig()
    {
        $this->requireAdminAccess();

        $db = Database::getInstance()->getConnection();

        // Get current configuration
        $stmt = $db->query("SELECT * FROM mpesa_config ORDER BY id DESC LIMIT 1");
        $config = $stmt->fetch(PDO::FETCH_ASSOC);

        $data = [
            'title' => 'M-Pesa Configuration - ' . APP_NAME,
            'config' => $config ?: []
        ];

        $this->view('admin.mpesa-config', $data);
    }

    /**
     * Update M-Pesa Configuration
     */
    public function updateMpesaConfig()
    {
        $this->requireAdminAccess();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('/admin/mpesa-config');
            return;
        }

        // CSRF validation
        if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== ($_SESSION['csrf_token'] ?? '')) {
            $_SESSION['error'] = 'Invalid request';
            $this->redirect('/admin/mpesa-config');
            return;
        }

        $db = Database::getInstance()->getConnection();

        $environment = $_POST['environment'] ?? 'sandbox';
        $consumerKey = $_POST['consumer_key'] ?? '';
        $consumerSecret = $_POST['consumer_secret'] ?? '';
        $shortCode = $_POST['short_code'] ?? '';
        $passKey = $_POST['pass_key'] ?? '';
        $callbackUrl = $_POST['callback_url'] ?? '';
        $isActive = isset($_POST['is_active']) ? 1 : 0;

        try {
            // Check if configuration exists
            $stmt = $db->query("SELECT id FROM mpesa_config LIMIT 1");
            $exists = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($exists) {
                // Update existing
                $stmt = $db->prepare("
                    UPDATE mpesa_config SET
                        environment = ?,
                        consumer_key = ?,
                        consumer_secret = ?,
                        short_code = ?,
                        pass_key = ?,
                        callback_url = ?,
                        is_active = ?,
                        updated_at = NOW()
                    WHERE id = ?
                ");
                $stmt->execute([
                    $environment, $consumerKey, $consumerSecret,
                    $shortCode, $passKey, $callbackUrl, $isActive, $exists['id']
                ]);
            } else {
                // Insert new
                $stmt = $db->prepare("
                    INSERT INTO mpesa_config (
                        environment, consumer_key, consumer_secret,
                        short_code, pass_key, callback_url, is_active
                    ) VALUES (?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([
                    $environment, $consumerKey, $consumerSecret,
                    $shortCode, $passKey, $callbackUrl, $isActive
                ]);
            }

            $_SESSION['success'] = 'M-Pesa configuration updated successfully';

        } catch (Exception $e) {
            $_SESSION['error'] = $this->friendlyErrorMessage($e, 'Error updating configuration.');
        }

        $this->redirect('/admin/mpesa-config');
    }

    /**
     * Plan Upgrades Management Page
     */
    public function viewPlanUpgrades()
    {
        $this->requireAdminAccess();

        $db = Database::getInstance()->getConnection();

        // Get statistics
        $stats = [
            'pending' => 0,
            'completed' => 0,
            'cancelled' => 0,
            'total_revenue' => 0
        ];

        $stmt = $db->query("
            SELECT
                status,
                COUNT(*) as count,
                SUM(prorated_amount) as total
            FROM plan_upgrade_requests
            GROUP BY status
        ");

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $stats[$row['status']] = $row['count'];
            if ($row['status'] === 'completed') {
                $stats['total_revenue'] = $row['total'];
            }
        }

        // Build filter query
        $where = ['1=1'];
        $params = [];

        if (!empty($_GET['status'])) {
            $where[] = 'pur.status = ?';
            $params[] = $_GET['status'];
        }

        if (!empty($_GET['from_date'])) {
            $where[] = 'DATE(pur.requested_at) >= ?';
            $params[] = $_GET['from_date'];
        }

        if (!empty($_GET['to_date'])) {
            $where[] = 'DATE(pur.requested_at) <= ?';
            $params[] = $_GET['to_date'];
        }

        // Get upgrade requests
        $sql = "
            SELECT
                pur.*,
                u.first_name, u.last_name, m.member_number,
                CONCAT(u.first_name, ' ', u.last_name) as member_name
            FROM plan_upgrade_requests pur
            JOIN members m ON pur.member_id = m.id
            JOIN users u ON m.user_id = u.id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY pur.requested_at DESC
            LIMIT 100
        ";

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $upgrades = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $data = [
            'title' => 'Plan Upgrade Management - ' . APP_NAME,
            'stats' => $stats,
            'upgrades' => $upgrades
        ];

        $this->view('admin.plan-upgrades', $data);
    }

    /**
     * Complete Plan Upgrade
     */
    public function completePlanUpgrade($id)
    {
        $this->requireAdminAccess();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('/admin/plan-upgrades');
            return;
        }

        $db = Database::getInstance()->getConnection();

        try {
            $db->beginTransaction();

            // Get upgrade request
            $stmt = $db->prepare("
                SELECT * FROM plan_upgrade_requests
                WHERE id = ? AND status = 'pending' AND payment_status = 'completed'
            ");
            $stmt->execute([$id]);
            $upgrade = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$upgrade) {
                throw new Exception('Upgrade request not found or not eligible for completion');
            }

            // Update member package
            $stmt = $db->prepare("UPDATE members SET package = ? WHERE id = ?");
            $stmt->execute([$upgrade['to_package'], $upgrade['member_id']]);

            // Update upgrade status
            $stmt = $db->prepare("
                UPDATE plan_upgrade_requests
                SET status = 'completed', processed_at = NOW(), processed_by = ?
                WHERE id = ?
            ");
            $stmt->execute([$_SESSION['user_id'], $id]);

            // Insert into upgrade history
            $stmt = $db->prepare("
                INSERT INTO plan_upgrade_history (
                    member_id, from_package, to_package,
                    amount, upgrade_date, processed_by
                ) VALUES (?, ?, ?, ?, NOW(), ?)
            ");
            $stmt->execute([
                $upgrade['member_id'],
                $upgrade['from_package'],
                $upgrade['to_package'],
                $upgrade['prorated_amount'],
                $_SESSION['user_id']
            ]);

            $db->commit();
            $_SESSION['success'] = 'Upgrade completed successfully';

        } catch (Exception $e) {
            $db->rollBack();
            $_SESSION['error'] = $this->friendlyErrorMessage($e, 'Error completing upgrade.');
        }

        $this->redirect('/admin/plan-upgrades');
    }

    /**
     * Cancel Plan Upgrade and Refund
     */
    public function cancelPlanUpgrade($id)
    {
        $this->requireAdminAccess();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('/admin/plan-upgrades');
            return;
        }

        $db = Database::getInstance()->getConnection();

        try {
            $db->beginTransaction();

            // Get upgrade request
            $stmt = $db->prepare("SELECT * FROM plan_upgrade_requests WHERE id = ?");
            $stmt->execute([$id]);
            $upgrade = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$upgrade) {
                throw new Exception('Upgrade request not found');
            }

            // Update upgrade status
            $stmt = $db->prepare("
                UPDATE plan_upgrade_requests
                SET status = 'cancelled', processed_at = NOW(), processed_by = ?
                WHERE id = ?
            ");
            $stmt->execute([$_SESSION['user_id'], $id]);

            // Record refund transaction if payment was completed
            if ($upgrade['payment_status'] === 'completed') {
                $stmt = $db->prepare("
                    INSERT INTO financial_transactions (
                        transaction_type, amount, member_id,
                        upgrade_request_id, status, description
                    ) VALUES (
                        'refund', ?, ?, ?, 'completed',
                        'Refund for cancelled plan upgrade'
                    )
                ");
                $stmt->execute([
                    $upgrade['prorated_amount'],
                    $upgrade['member_id'],
                    $id
                ]);
            }

            $db->commit();
            $_SESSION['success'] = 'Upgrade cancelled and refund processed';

        } catch (Exception $e) {
            $db->rollBack();
            $_SESSION['error'] = $this->friendlyErrorMessage($e, 'Error cancelling upgrade.');
        }

        $this->redirect('/admin/plan-upgrades');
    }

    /**
     * Approve Plan Upgrade (admin)
     */
    public function approvePlanUpgrade($id)
    {
        $this->requireAdminAccess();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('/admin/plan-upgrades');
            return;
        }

        try {
            require_once 'app/services/PlanUpgradeService.php';
            $service = new PlanUpgradeService();
            $service->approveUpgrade($id, $_SESSION['user_id'] ?? null);
            $_SESSION['success'] = 'Upgrade approved. Payment initiation queued.';
        } catch (Exception $e) {
            $_SESSION['error'] = $this->friendlyErrorMessage($e, 'Error approving upgrade.');
        }

        $this->redirect('/admin/plan-upgrades');
    }

    /**
     * Reject Plan Upgrade (admin)
     */
    public function rejectPlanUpgrade($id)
    {
        $this->requireAdminAccess();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('/admin/plan-upgrades');
            return;
        }

        $reason = $_POST['reason'] ?? 'Rejected by admin';

        try {
            require_once 'app/services/PlanUpgradeService.php';
            $service = new PlanUpgradeService();
            $service->rejectUpgrade($id, $reason, $_SESSION['user_id'] ?? null);
            $_SESSION['success'] = 'Upgrade request rejected';
        } catch (Exception $e) {
            $_SESSION['error'] = $this->friendlyErrorMessage($e, 'Error rejecting upgrade.');
        }

        $this->redirect('/admin/plan-upgrades');
    }

    /**
     * Financial Dashboard
     */
    public function viewFinancialDashboard()
    {
        $this->requireAdminAccess();
        $this->initAdminModels();

        $db = Database::getInstance()->getConnection();

        // Date range from filters or default to current month
        $fromDate = $_GET['from_date'] ?? date('Y-m-01');
        $toDate = $_GET['to_date'] ?? date('Y-m-d');

        // Get KPIs from the authoritative payment and commission records.
        $stmt = $db->prepare("
            SELECT
                COALESCE(SUM(CASE WHEN payment_type IN ('monthly', 'registration', 'reactivation') THEN amount ELSE 0 END), 0) as total_payments,
                COALESCE(SUM(CASE WHEN payment_type NOT IN ('monthly', 'registration', 'reactivation') OR payment_type IS NULL THEN amount ELSE 0 END), 0) as total_upgrades,
                COUNT(DISTINCT member_id) as paying_members
            FROM payments
            WHERE DATE(COALESCE(payment_date, created_at)) BETWEEN ? AND ?
              AND status = 'completed'
        ");
        $stmt->execute([$fromDate, $toDate]);
        $kpis = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt = $db->prepare("
            SELECT
                COALESCE(SUM(commission_amount), 0) as total_commissions,
                COUNT(DISTINCT agent_id) as earning_agents
            FROM agent_commissions
            WHERE status = 'paid'
              AND DATE(COALESCE(paid_at, created_at)) BETWEEN ? AND ?
        ");
        $stmt->execute([$fromDate, $toDate]);
        $commissionKpis = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $kpis['total_commissions'] = (float)($commissionKpis['total_commissions'] ?? 0);
        $kpis['earning_agents'] = (int)($commissionKpis['earning_agents'] ?? 0);
        $kpis['total_refunds'] = 0;

        $kpis['net_revenue'] = ($kpis['total_payments'] + $kpis['total_upgrades']) -
                               ($kpis['total_commissions'] + $kpis['total_refunds']);
        $kpis['revenue_change'] = 0; // Calculate vs previous period if needed
        $kpis['total_revenue'] = $kpis['total_payments'] + $kpis['total_upgrades'];

        // Get monthly summary
        $stmt = $db->prepare("
            SELECT
                p.month,
                p.total_payments,
                COALESCE(c.total_commissions, 0) as total_commissions,
                p.total_upgrades,
                0 as total_refunds,
                p.paying_members,
                COALESCE(c.earning_agents, 0) as earning_agents
            FROM (
                SELECT
                    DATE_FORMAT(COALESCE(payment_date, created_at), '%Y-%m') as month,
                    COALESCE(SUM(CASE WHEN payment_type IN ('monthly', 'registration', 'reactivation') THEN amount ELSE 0 END), 0) as total_payments,
                    COALESCE(SUM(CASE WHEN payment_type NOT IN ('monthly', 'registration', 'reactivation') OR payment_type IS NULL THEN amount ELSE 0 END), 0) as total_upgrades,
                    COUNT(DISTINCT member_id) as paying_members
                FROM payments
                WHERE status = 'completed'
                GROUP BY DATE_FORMAT(COALESCE(payment_date, created_at), '%Y-%m')
            ) p
            LEFT JOIN (
                SELECT
                    DATE_FORMAT(COALESCE(paid_at, created_at), '%Y-%m') as month,
                    COALESCE(SUM(commission_amount), 0) as total_commissions,
                    COUNT(DISTINCT agent_id) as earning_agents
                FROM agent_commissions
                WHERE status = 'paid'
                GROUP BY DATE_FORMAT(COALESCE(paid_at, created_at), '%Y-%m')
            ) c ON c.month = p.month
            ORDER BY p.month DESC
            LIMIT 12
        ");
        $stmt->execute();
        $monthlySummary = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Get top agents
        $stmt = $db->query("
            SELECT
                a.id,
                a.agent_number,
                TRIM(CONCAT(COALESCE(a.first_name, u.first_name, ''), ' ', COALESCE(a.last_name, u.last_name, ''))) as agent_name,
                COUNT(DISTINCT m.id) as total_members,
                COALESCE(SUM(CASE WHEN ac.status = 'paid' THEN ac.commission_amount ELSE 0 END), 0) as total_commissions
            FROM agents a
            LEFT JOIN users u ON a.user_id = u.id
            LEFT JOIN members m ON a.id = m.agent_id
            LEFT JOIN agent_commissions ac ON a.id = ac.agent_id
            WHERE a.status = 'active'
            GROUP BY a.id, a.agent_number, a.first_name, a.last_name, u.first_name, u.last_name
            ORDER BY total_members DESC, total_commissions DESC
            LIMIT 10
        ");
        $topAgents = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Get recent transactions
        $stmt = $db->prepare("
            SELECT
                p.id,
                COALESCE(p.payment_date, p.created_at) as transaction_date,
                COALESCE(p.payment_type, 'payment') as transaction_type,
                p.amount,
                m.member_number,
                m.package,
                TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) as member_name
            FROM payments p
            LEFT JOIN members m ON p.member_id = m.id
            LEFT JOIN users u ON m.user_id = u.id
            WHERE DATE(COALESCE(p.payment_date, p.created_at)) BETWEEN ? AND ?
              AND p.status = 'completed'
            ORDER BY COALESCE(p.payment_date, p.created_at) DESC
            LIMIT 20
        ");
        $stmt->execute([$fromDate, $toDate]);
        $recentTransactions = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $paymentPerformance = $this->paymentStatusService->getFinancialDashboardData([
            'date_from' => $fromDate,
            'date_to' => $toDate,
        ]);

        $data = [
            'title' => 'Financial Dashboard - ' . APP_NAME,
            'kpis' => $kpis,
            'monthly_summary' => $monthlySummary,
            'top_agents' => $topAgents,
            'recent_transactions' => $recentTransactions,
            'payment_performance' => $paymentPerformance
        ];

        $this->view('admin.financial-dashboard', $data);
    }

    /**
     * View all payout requests (admin)
     */
    public function payoutRequests()
    {
        $this->requireAdminAccess();

        $status = $_GET['status'] ?? 'all';
        $agentId = $_GET['agent_id'] ?? null;

        // Get payout requests based on filters
        if ($status !== 'all') {
            $payoutRequests = $this->payoutRequestModel->getAllPayouts($status);
        } else {
            $payoutRequests = $this->payoutRequestModel->getAllPayouts();
        }

        // Filter by agent if specified
        if ($agentId) {
            $payoutRequests = array_filter($payoutRequests, function($request) use ($agentId) {
                return $request['agent_id'] == $agentId;
            });
        }

        // Get statistics
        $stats = [
            'total' => 0,
            'requested' => 0,
            'processing' => 0,
            'paid' => 0,
            'rejected' => 0,
            'total_amount' => 0
        ];

        foreach ($payoutRequests as $request) {
            $stats['total']++;
            $stats[$request['status']]++;
            if ($request['status'] === 'paid') {
                $stats['total_amount'] += $request['amount'];
            }
        }

        $data = [
            'title' => 'Payout Requests - Admin',
            'payout_requests' => $payoutRequests,
            'stats' => $stats,
            'status_filter' => $status,
            'agent_id' => $agentId
        ];

        $this->view('admin.payout-requests', $data);
    }

    public function platinumRequests()
    {
        $this->requireAdmin();
        $coverages = (new PlatinumCoverage())->pending();
        $eligibilityService = new PlatinumEligibilityService();

        $inpatientRequests = $this->db->fetchAll("SELECT ir.*, m.member_number, u.first_name, u.last_name FROM inpatient_requests ir JOIN members m ON m.id = ir.member_id JOIN users u ON u.id = m.user_id WHERE ir.status IN ('submitted', 'under_review') ORDER BY ir.created_at ASC");
        foreach ($inpatientRequests as &$request) {
            $request['remaining_days'] = $eligibilityService->remainingDays((int) $request['platinum_coverage_id']);
        }
        unset($request);

        // Decided history so admins can audit past decisions without a DB query.
        $recentDecisions = $this->db->fetchAll(
            "SELECT ir.*, m.member_number, u.first_name, u.last_name
             FROM inpatient_requests ir
             JOIN members m ON m.id = ir.member_id
             JOIN users u ON u.id = m.user_id
             WHERE ir.status NOT IN ('submitted', 'under_review')
             ORDER BY ir.reviewed_at DESC, ir.updated_at DESC
             LIMIT 25"
        );

        $this->view('admin.platinum-requests', [
            'coverages' => $coverages,
            'inpatientRequests' => $inpatientRequests,
            'recentDecisions' => $recentDecisions,
            // Dynamic member picker restricted to members who actually hold Platinum.
            'platinumMembers' => (new PlatinumCoverage())->membersWithPlatinum(),
            'activePlatinumCount' => (int) ($this->db->fetch("SELECT COUNT(*) AS total FROM platinum_coverages WHERE status = 'active'")['total'] ?? 0),
            'csrf_token' => $this->generateCsrfToken()
        ]);
    }

    public function processPlatinumRequest($id)
    {
        $this->requireAdmin();
        $this->validateCsrf();
        $coverage = new PlatinumCoverage();
        $action = $_POST['action'] ?? '';
        if (!in_array($action, ['approve', 'reject'], true)) {
            $_SESSION['error'] = 'Select a valid action.';
            $this->redirect('/admin/platinum-requests');
        }
        $requested = $coverage->find((int) $id);
        if (!$requested || $requested['status'] !== 'pending_approval') {
            $_SESSION['error'] = 'This Platinum request has already been processed.';
            $this->redirect('/admin/platinum-requests');
        }
        try {
            if ($action === 'approve') {
                $coverage->approve((int) $id, (int) $_SESSION['user_id']);
                $_SESSION['success'] = 'Platinum coverage approved. The maturity period has started.';
            } else {
                $coverage->reject((int) $id, (int) $_SESSION['user_id']);
                $_SESSION['success'] = 'Platinum coverage rejected.';
            }
            $draftId = $this->notifyPlatinumDecision((int) $id, $action === 'approve' ? 'active' : 'rejected');
            if ($draftId) {
                $_SESSION['sms_review_return'] = '/admin/platinum-requests?section=coverage#coverage-requests';
                $this->redirect('/sms-review?draft=' . $draftId);
                return;
            }
        } catch (Throwable $e) {
            error_log('Platinum request processing failed: ' . $e->getMessage());
            $_SESSION['error'] = 'Unable to process this Platinum request. Please try again.';
        }
        $this->redirect('/admin/platinum-requests?section=coverage#coverage-requests');
    }

    /**
     * Notify a member by SMS/email once their Platinum coverage request has been decided.
     */
    private function notifyPlatinumDecision(int $coverageId, string $decision): ?int
    {
        try {
            $coverage = $this->db->fetch(
                "SELECT pc.*, u.phone, u.email, u.first_name FROM platinum_coverages pc
                 JOIN members m ON m.id = pc.member_id
                 JOIN users u ON u.id = m.user_id
                 WHERE pc.id = :id",
                ['id' => $coverageId]
            );
            if (!$coverage) {
                return null;
            }
            $name = $coverage['first_name'] ?: 'Member';
            $maturityDate = !empty($coverage['maturity_date']) ? date('d M Y', strtotime($coverage['maturity_date'])) : '';
            $message = $decision === 'active'
                ? "Dear {$name}, your SHENA Platinum cover is approved. Your waiting period ends on {$maturityDate}. Your hospital benefits become available after this date. - Shena Companion"
                : "Dear {$name}, your SHENA Platinum request was not approved. You may submit a new request from your portal or contact SHENA for clarification. - Shena Companion";
            $result = (new SmsService())->sendSms($coverage['phone'], $message, [
                'source' => 'Platinum coverage decision',
                'key' => 'platinum-decision:' . $coverageId . ':' . $decision,
            ]);
            return !empty($result['draft_id']) ? (int) $result['draft_id'] : null;
        } catch (Throwable $exception) {
            error_log('Platinum decision notification failed: ' . $exception->getMessage());
            return null;
        }
    }

    public function processInpatientRequest($id)
    {
        $this->requireAdmin();
        $this->validateCsrf();
        try {
            $approvedDays = ($_POST['decision'] ?? '') === 'reject'
                ? null
                : filter_var($_POST['approved_days'] ?? null, FILTER_VALIDATE_INT);
            $adminNotes = trim((string) ($_POST['admin_notes'] ?? ''));
            $authorizeLateDocuments = ($_POST['authorize_late_documents'] ?? '') === '1';
            $overrideBalance = ($_POST['override_balance'] ?? '') === '1';
            $overrideReason = trim((string) ($_POST['override_reason'] ?? ''));
            if ($overrideBalance && $overrideReason === '') {
                $_SESSION['error'] = 'An override reason is required to approve beyond the remaining day balance.';
                $this->redirect('/admin/platinum-requests');
                return;
            }
            if ($approvedDays && $authorizeLateDocuments) {
                (new ClaimEvidenceService())->recordReview('inpatient', (int) $id, (int) $_SESSION['user_id'], 'exception', $adminNotes);
            }
            $result = (new PlatinumEligibilityService())->approveInpatientRequest((int) $id, (int) $_SESSION['user_id'], $approvedDays ?: null, $adminNotes, $overrideBalance, $overrideReason);
            $_SESSION['success'] = 'Inpatient request ' . $result['status'] . '.';
            $this->notifyInpatientDecision((int) $id, (string) $result['status'], (int) ($result['approved_days'] ?? 0));
        } catch (Throwable $exception) {
            $message = $exception->getMessage();
            if (str_contains($message, 'claim documents page')) {
                $_SESSION['evidence_message'] = str_replace(' Open the claim documents page.', '.', $message);
                $this->redirect('/claim-documents/inpatient/' . (int) $id);
                return;
            }
            $_SESSION['error'] = $message;
        }
        $this->redirect('/admin/inpatient-requests/view/' . (int) $id);
    }

    public function viewInpatientRequest($id)
    {
        $this->requireAdmin();
        $requestId = (int) $id;
        $request = $this->db->fetch(
            "SELECT ir.*, m.member_number, u.phone AS member_phone, u.first_name, u.last_name
             FROM inpatient_requests ir
             JOIN members m ON m.id = ir.member_id
             JOIN users u ON u.id = m.user_id
             WHERE ir.id = :id",
            ['id' => $requestId]
        );
        if (!$request) {
            $_SESSION['error'] = 'Hospital request not found.';
            $this->redirect('/admin/platinum-requests?section=inpatient#inpatient-requests');
            return;
        }
        $evidence = new ClaimEvidenceService();
        $documents = $evidence->documents('inpatient', $requestId);
        $documentReview = $evidence->review('inpatient', $requestId);
        $this->view('admin.inpatient-request-view', [
            'request' => $request,
            'documents' => $documents,
            'missing_documents' => ClaimEvidenceService::missing('inpatient', $documents),
            'deadline' => ClaimEvidenceService::deadline('inpatient', $request),
            'documents_late' => !ClaimEvidenceService::submittedOnTime('inpatient', $request, $documents),
            'document_review' => $documentReview,
            'remaining_days' => (new PlatinumEligibilityService())->remainingDays((int) $request['platinum_coverage_id']),
            'csrf_token' => $this->generateCsrfToken(),
        ]);
    }

    /**
     * Admin-side creation of an inpatient request on a member's behalf (phone/paper submissions),
     * mirroring the admin-created claims pattern. Can optionally bypass member-side eligibility gating
     * (maturity / active status) with a mandatory override reason, for genuine exception handling.
     */
    public function submitInpatientRequestForMember()
    {
        $this->requireAdmin();
        $_SESSION['inpatient_form'] = array_filter($_POST, fn($key) => $key !== 'csrf_token', ARRAY_FILTER_USE_KEY);

        try {
            $this->validateCsrf();
            $memberId = (int) ($_POST['member_id'] ?? 0);
            $coverageId = (int) ($_POST['platinum_coverage_id'] ?? 0);
            $override = ($_POST['override_eligibility'] ?? '') === '1';
            $overrideReason = trim((string) ($_POST['override_reason'] ?? ''));

            $coverage = $this->db->fetch('SELECT * FROM platinum_coverages WHERE id = :id AND member_id = :member_id', ['id' => $coverageId, 'member_id' => $memberId]);
            if (!$coverage) {
                $_SESSION['inpatient_form_error'] = 'Select a valid member and Platinum coverage.';
                $this->redirect('/admin/platinum-requests');
                return;
            }

            $admissionDate = trim((string) ($_POST['admission_date'] ?? ''));
            $requestedDays = filter_var($_POST['requested_days'] ?? null, FILTER_VALIDATE_INT);
            $patientName = trim((string) ($_POST['patient_name'] ?? ''));
            $facilityName = trim((string) ($_POST['facility_name'] ?? ''));
            $facilityLocation = trim((string) ($_POST['facility_location'] ?? ''));

            $missing = [];
            foreach (['patient_name'=>'Patient name', 'facility_name'=>'Hospital name', 'facility_location'=>'Hospital location', 'admission_date'=>'Admission date'] as $key=>$label) {
                if (trim((string)($_POST[$key] ?? '')) === '') $missing[] = $label . ' is required.';
            }
            if (!$requestedDays || $requestedDays < 1 || $requestedDays > 20) $missing[] = 'Requested days must be a whole number from 1 to 20.';
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $admissionDate);
            if ($admissionDate !== '' && (!$date || $date->format('Y-m-d') !== $admissionDate)) $missing[] = 'Enter a valid admission date.';
            if ($missing) {
                $_SESSION['inpatient_form_error'] = implode(' ', $missing);
                $this->redirect('/admin/platinum-requests');
                return;
            }

            if (!$override) {
                $eligibility = (new PlatinumEligibilityService())->eligibility($coverageId, $admissionDate, $requestedDays);
                if (empty($eligibility['eligible'])) {
                    $_SESSION['inpatient_form_error'] = ($eligibility['reason'] ?? 'This request is not eligible.') . ' Use the admin override option if this is a genuine exception.';
                    $this->redirect('/admin/platinum-requests');
                    return;
                }
            } elseif ($overrideReason === '') {
                $_SESSION['inpatient_form_error'] = 'An override reason is required when bypassing eligibility checks.';
                $this->redirect('/admin/platinum-requests');
                return;
            }

            $requestId = $this->db->insert('inpatient_requests', [
                'member_id' => $memberId,
                'admin_created' => 1,
                'status' => 'submitted',
                'created_by' => (int) $_SESSION['user_id'],
                'platinum_coverage_id' => $coverageId,
                'covered_person_type' => $coverage['covered_person_type'],
                'covered_person_id' => $coverage['covered_person_id'],
                'patient_name' => $patientName,
                'facility_name' => $facilityName,
                'facility_location' => $facilityLocation,
                'facility_contact' => trim((string) ($_POST['facility_contact'] ?? '')),
                'admission_date' => $admissionDate,
                'requested_days' => $requestedDays,
                'admission_reference' => trim((string) ($_POST['admission_reference'] ?? '')),
                'eligibility_override_reason' => $override ? $overrideReason : null,
            ]);
            (new ClaimReceiptService())->notify('inpatient', (int)$requestId);
            unset($_SESSION['inpatient_form'], $_SESSION['inpatient_form_error']);
            $_SESSION['success'] = 'Hospital request #' . $requestId . ' saved for ' . $patientName . '. It is now awaiting review.';
        } catch (Throwable $e) {
            error_log('Admin-created inpatient request failed: ' . $e->getMessage());
            $_SESSION['inpatient_form_error'] = 'The hospital request was not saved because of a system error. Your entries are retained. Please contact support if this continues.';
        }
        $this->redirect('/admin/platinum-requests');
    }

    /**
     * Directly activate Platinum for a principal or corporate Basic coverage group.
     */
    public function migrateMemberToPlatinum($id)
    {
        $this->requireAdmin();
        $this->validateCsrf();
        $this->initAdminModels();
        $connection = $this->db->getConnection();
        try {
            $connection->beginTransaction();
            // Serialize conversion and notification against changes to this account.
            $this->db->fetch('SELECT id FROM members WHERE id = :id FOR UPDATE', ['id' => (int)$id]);
            $member = $this->memberModel->getMemberById((int)$id);
            if (!$member) throw new RuntimeException('Member not found.');
            if (($member['status'] ?? '') !== 'active') throw new RuntimeException('Activate the member account before changing its cover to Platinum.');
            $type = $_POST['covered_person_type'] ?? 'principal';
            $personId = $type === 'principal' ? null : filter_var($_POST['covered_person_id'] ?? null, FILTER_VALIDATE_INT);
            if (!in_array($type, ['principal', 'corporate_member'], true) || ($type !== 'principal' && (!$personId || $personId < 1))) {
                throw new RuntimeException('Choose the principal member or an additional member on this account.');
            }
            $owner = $member;
            if ($type === 'corporate_member') {
                $this->db->fetch('SELECT id FROM member_corporate_members WHERE id = :id FOR UPDATE', ['id' => $personId]);
                $owner = $this->corporateMemberModel->find($personId);
                if (!$owner || (int)$owner['member_id'] !== (int)$id || ($owner['status'] ?? '') !== 'active') {
                    throw new RuntimeException('Choose an active additional member attached to this account.');
                }
            }
            $packageKey = PlatinumPricingService::resolvePackageKey($owner);
            $dateOfBirth = $owner['date_of_birth'] ?? null;
            $quote = (new PlatinumPricingService())->quote($packageKey, $dateOfBirth);
            if (!$quote) throw new RuntimeException('No cover was changed. Choose an exact Basic package and enter a valid date of birth for the adult coverage owner. The date of birth sets the waiting period; the selected package sets the price.');
            $token = PlatinumPricingService::quoteToken((int)$id, $type, $personId, $quote);
            if (!hash_equals($token, (string)($_POST['reviewed_quote'] ?? ''))) throw new RuntimeException('The package or waiting period changed after this page was loaded. Reload and review the new amount before saving.');
            $rows = $this->db->fetchAll('SELECT * FROM platinum_coverages WHERE member_id = :member_id AND covered_person_type = :type AND covered_person_id <=> :person_id ORDER BY id DESC FOR UPDATE', ['member_id' => (int)$id, 'type' => $type, 'person_id' => $personId]);
            if (count($rows) > 1) throw new RuntimeException('This member has more than one coverage record for the same group. Review the records before converting.');
            $existing = $rows[0] ?? null;
            if ($existing && $existing['status'] === 'active') {
                $_SESSION['info'] = 'Platinum is already active. No price or waiting period was changed, and no SMS was sent. Use Edit Member to correct the assigned package.';
            } else {
                $months = (int)$quote['maturity_months'];
                $fields = [
                    'status' => 'active', 'activation_method' => 'admin_direct',
                    'monthly_contribution' => $quote['amount'], 'maturity_months' => $months,
                    'package_key' => $quote['package_key'], 'package_name' => $quote['package_name'],
                    'requested_at' => date('Y-m-d H:i:s'), 'approved_at' => date('Y-m-d H:i:s'),
                    'approved_by' => (int)$_SESSION['user_id'], 'effective_from' => date('Y-m-d'),
                    'maturity_date' => date('Y-m-d', strtotime("+{$months} months")), 'coverage_ends_at' => null,
                    'override_reason' => trim((string)($_POST['reason'] ?? '')), 'override_by' => (int)$_SESSION['user_id'],
                    'override_at' => date('Y-m-d H:i:s'),
                ];
                if ($existing) $this->db->update('platinum_coverages', $fields, 'id = :id', ['id' => $existing['id']]);
                else $this->db->insert('platinum_coverages', array_merge(['member_id' => (int)$id, 'covered_person_type' => $type, 'covered_person_id' => $personId], $fields));
                $this->db->insert('activity_logs', ['user_id' => (int)$_SESSION['user_id'], 'action' => 'platinum_conversion', 'details' => json_encode(['member_id' => (int)$id, 'before' => $existing, 'after' => $fields, 'covered_person_type' => $type, 'covered_person_id' => $personId])]);
                $_SESSION['success'] = 'Platinum saved for ' . $quote['package_name'] . '. Monthly amount for this cover: KES ' . number_format($quote['amount'], 2) . '. No SMS was sent. Review the account update below when you are ready to notify the member.';
            }
            $connection->commit();
            $_SESSION['account_sms_pending'][(int)$id] = ['type' => 'conversion'];
            unset($_SESSION['account_sms_edits'][(int)$id]);
            $_SESSION['sms_feedback_target'] = '/admin/members/view/' . (int)$id . '#account-update-sms';
        } catch (Throwable $e) {
            if ($connection->inTransaction()) $connection->rollBack();
            $_SESSION['error'] = $e instanceof RuntimeException ? $e->getMessage() : 'The cover could not be saved. No SMS was sent. Please try again.';
        }
        $this->redirect('/admin/members/view/' . (int)$id);
    }

    /** Return one active Platinum group to its selected Basic package. */
    public function revertMemberPlatinumToBasic($id)
    {
        $this->requireAdmin();
        $this->validateCsrf();
        $this->initAdminModels();
        $connection = $this->db->getConnection();
        try {
            $connection->beginTransaction();
            $this->db->fetch('SELECT id FROM members WHERE id = :id FOR UPDATE', ['id' => (int)$id]);
            $coverageId = (int)($_POST['platinum_coverage_id'] ?? 0);
            $coverage = $this->db->fetch('SELECT * FROM platinum_coverages WHERE id = :id AND member_id = :member_id FOR UPDATE', ['id' => $coverageId, 'member_id' => (int)$id]);
            if (!$coverage) throw new RuntimeException('Coverage was not found on this account.');
            if ($coverage['status'] === 'cancelled') {
                $_SESSION['info'] = 'This cover is already Basic. Nothing changed and no SMS was sent.';
            } elseif ($coverage['status'] !== 'active') {
                throw new RuntimeException('Only an active Platinum cover can be returned to Basic.');
            } else {
                $fields = ['status' => 'cancelled', 'coverage_ends_at' => date('Y-m-d'), 'override_reason' => trim((string)($_POST['reason'] ?? 'Admin returned coverage to Basic')), 'override_by' => (int)$_SESSION['user_id'], 'override_at' => date('Y-m-d H:i:s')];
                $this->db->update('platinum_coverages', $fields, 'id = :id', ['id' => $coverageId]);
                $this->db->insert('activity_logs', ['user_id' => (int)$_SESSION['user_id'], 'action' => 'platinum_reversal', 'details' => json_encode(['member_id' => (int)$id, 'coverage_id' => $coverageId, 'before' => $coverage, 'after' => $fields])]);
                $_SESSION['success'] = 'Basic cover restored. No SMS was sent. Review and send the final account update when your corrections are complete.';
            }
            $connection->commit();
            $_SESSION['account_sms_pending'][(int)$id] = ['type' => 'conversion'];
            unset($_SESSION['account_sms_edits'][(int)$id]);
            $_SESSION['sms_feedback_target'] = '/admin/members/view/' . (int)$id . '#account-update-sms';
        } catch (Throwable $e) {
            if ($connection->inTransaction()) $connection->rollBack();
            $_SESSION['error'] = $e instanceof RuntimeException ? $e->getMessage() : 'The cover could not be changed. Please try again.';
        }
        $this->redirect('/admin/members/view/' . (int)$id);
    }

    public function notifyMemberAccountChange($id)
    {
        $this->requireAdmin();
        $this->validateCsrf();
        $this->initAdminModels();
        $connection = $this->db->getConnection();
        try {
            $connection->beginTransaction();
            $this->db->fetch('SELECT id FROM members WHERE id = :id FOR UPDATE', ['id' => (int)$id]);
            $member = $this->memberModel->getMemberWithUser((int)$id);
            if (!$member) throw new RuntimeException('Member not found.');
            $queueId = (new AccountChangeNotificationService())->queue($member, (string)($_POST['reviewed_token'] ?? ''), (string)($_POST['message'] ?? ''));
            $this->db->insert('activity_logs', ['user_id' => (int)$_SESSION['user_id'], 'action' => 'account_update_sms_queued', 'details' => json_encode(['member_id' => (int)$id, 'sms_queue_id' => $queueId])]);
            $connection->commit();
            unset($_SESSION['account_sms_pending'][(int)$id], $_SESSION['account_sms_edits'][(int)$id]);
            try {
                require_once __DIR__ . '/../services/BulkSmsService.php';
                $result = (new BulkSmsService())->processQueueByIds([$queueId]);
                if (!empty($result['submitted_count'])) {
                    $_SESSION['success'] = 'Your account update was submitted to the SMS provider. Delivery confirmation will appear in SMS history.';
                } elseif (!empty($result['failed_count'])) {
                    $_SESSION['warning'] = 'The account is saved, but SMS submission was not confirmed. Check SMS history before retrying.';
                } else {
                    $_SESSION['info'] = 'The account update is queued or is already being processed. Check SMS history for its status.';
                }
            } catch (Throwable $deliveryError) {
                $_SESSION['warning'] = 'The account update was saved in SMS history, but submission could not be confirmed. Check its status before retrying.';
            }
        } catch (Throwable $e) {
            if ($connection->inTransaction()) $connection->rollBack();
            $_SESSION['error'] = $e instanceof RuntimeException ? $e->getMessage() : 'The SMS could not be queued. No new notification was saved.';
            $_SESSION['account_sms_edits'][(int)$id] = (string)($_POST['message'] ?? '');
            $_SESSION['account_sms_pending'][(int)$id] ??= ['type' => 'account_update'];
            $_SESSION['sms_feedback_target'] = '/admin/members/view/' . (int)$id . '#account-update-sms';
        }
        $this->redirect('/admin/members/view/' . (int)$id);
    }

    /**
     * Remind the admin to review the final account update after a contribution change.
     */
    private function notifyContributionChange(array $member, float $oldAmount, float $newAmount, array $change = []): void
    {
        $packageChanged = !empty($change['new_package']) && ($change['old_package'] ?? '') !== $change['new_package'];
        if (abs($oldAmount - $newAmount) >= 0.01 || $packageChanged || ($change['type'] ?? '') === 'household_update') {
            $_SESSION['account_sms_pending'][(int)$member['id']] = array_merge($change, [
                'type' => $packageChanged ? 'package_update' : ($change['type'] ?? 'amount_update'),
                'old_amount' => $oldAmount, 'new_amount' => $newAmount,
            ]);
            unset($_SESSION['account_sms_edits'][(int)$member['id']]);
            $_SESSION['sms_feedback_target'] = '/admin/members/view/' . (int)$member['id'] . '#account-update-sms';
            $_SESSION['info'] = 'The new monthly amount is saved. No SMS was sent. Open the member profile to review and send one final account update.';
        }
    }

    /**
     * Notify a member by SMS once their inpatient day request has been decided.
     */
    private function notifyInpatientDecision(int $requestId, string $status, int $approvedDays): void
    {
        try {
            $request = $this->db->fetch(
                "SELECT ir.*, u.phone, u.first_name FROM inpatient_requests ir
                 JOIN members m ON m.id = ir.member_id
                 JOIN users u ON u.id = m.user_id
                 WHERE ir.id = :id",
                ['id' => $requestId]
            );
            if (!$request) {
                return;
            }
            $name = $request['first_name'] ?: 'Member';
            if (in_array($status, ['approved', 'partially_approved'], true)) {
                $dayLabel = $approvedDays === 1 ? 'day' : 'days';
                $message = "Dear {$name}, SHENA has approved {$approvedDays} inpatient support {$dayLabel} for {$request['patient_name']} at {$request['facility_name']}. Next, call 0748585067 to confirm the hospital's payment instructions and contact person. SHENA will then coordinate the approved support with the hospital.";
            } else {
                $message = "Dear {$name}, your inpatient request for {$request['patient_name']} was not approved. Please call 0748585067 for the reason and guidance on what to do next.";
            }
            $message .= " - Shena Companion";
            (new SmsService())->sendSms($request['phone'], $message);
        } catch (Throwable $exception) {
            error_log('Inpatient decision notification failed: ' . $exception->getMessage());
        }
    }

    /**
     * Process (approve/reject) a payout request
     */
    public function processPayoutRequest($payoutId)
    {
        $this->requireAdminAccess();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $_SESSION['error'] = 'Invalid request method.';
            $this->redirect('/admin/payouts');
            return;
        }

        $action = $_POST['action'] ?? '';
        $paymentReference = $_POST['payment_reference'] ?? '';
        $adminNotes = $_POST['admin_notes'] ?? '';

        $payout = $this->payoutRequestModel->getPayoutById($payoutId);

        if (!$payout) {
            $_SESSION['error'] = 'Payout request not found.';
            $this->redirect('/admin/payouts');
            return;
        }

        // Handle mark_paid action separately - requires status to be 'processing'
        if ($action === 'mark_paid') {
            // Verify payout is in 'processing' status for mark_paid action
            if ($payout['status'] !== 'processing') {
                $_SESSION['error'] = 'Payout request must be in processing status to mark as paid.';
                $this->redirect('/admin/payouts');
                return;
            }

            try {
                $result = $this->payoutRequestModel->markAsPaid($payoutId);

                if ($result) {
                    // Send notification to agent
                    $notification = new InAppNotificationService();
                    $notification->notifyUser(
                        $payout['user_id'],
                        [
                            'subject' => 'Payout Completed',
                            'message' => "Your payout of KES " . number_format($payout['amount'], 2) . " has been marked as paid.",
                            'action_url' => '/agent/payouts',
                            'action_text' => 'View Payouts'
                        ]
                    );

                    $_SESSION['success'] = 'Payout marked as paid successfully.';
                } else {
                    $_SESSION['error'] = 'Failed to mark payout as paid. The payout may have already been processed.';
                }
            } catch (Exception $e) {
                error_log('Mark as paid error: ' . $e->getMessage());
                $_SESSION['error'] = $this->friendlyErrorMessage($e, 'Error marking payout as paid.');
            }

            $this->redirect('/admin/payouts');
            return;
        }

        // For approve/reject actions, verify payout is in 'requested' status
        if ($payout['status'] !== 'requested') {
            $_SESSION['error'] = 'Payout request has already been processed.';
            $this->redirect('/admin/payouts');
            return;
        }

        try {
            if ($action === 'approve') {
                // Process the payout (mark as processing)
                $result = $this->payoutRequestModel->processPayout(
                    $payoutId,
                    $_SESSION['user_id'],
                    $paymentReference,
                    $adminNotes
                );

                if ($result) {
                    // Send notification to agent
                    $notification = new InAppNotificationService();
                    $notification->notifyUser(
                        $payout['user_id'],
                        [
                            'subject' => 'Payout Request Approved',
                            'message' => "Your payout request of KES " . number_format($payout['amount'], 2) . " has been approved and is being processed. Reference: " . ($paymentReference ?: 'N/A'),
                            'action_url' => '/agent/payouts',
                            'action_text' => 'View Payouts'
                        ]
                    );

                    $_SESSION['success'] = 'Payout request approved and marked as processing.';
                } else {
                    $_SESSION['error'] = 'Failed to process payout request.';
                }
            } elseif ($action === 'reject') {
                // Reject the payout
                $result = $this->payoutRequestModel->rejectPayout(
                    $payoutId,
                    $_SESSION['user_id'],
                    $adminNotes
                );

                if ($result) {
                    // Send notification to agent
                    $notification = new InAppNotificationService();
                    $notification->notifyUser(
                        $payout['user_id'],
                        [
                            'subject' => 'Payout Request Rejected',
                            'message' => "Your payout request of KES " . number_format($payout['amount'], 2) . " has been rejected. Reason: " . $adminNotes,
                            'action_url' => '/agent/payouts',
                            'action_text' => 'View Payouts'
                        ]
                    );

                    $_SESSION['success'] = 'Payout request rejected.';
                } else {
                    $_SESSION['error'] = 'Failed to reject payout request.';
                }
            } else {
                $_SESSION['error'] = 'Invalid action specified.';
            }
        } catch (Exception $e) {
            error_log('Payout processing error: ' . $e->getMessage());
            $_SESSION['error'] = $this->friendlyErrorMessage($e, 'Error processing payout.');
        }

        // Redirect back to agent details if agent_id is provided, otherwise to payouts list
        if (!empty($_POST['redirect_to_agent'])) {
            $this->redirect('/admin/agents/view/' . $payout['agent_id']);
        } else {
            $this->redirect('/admin/payouts');
        }
    }

    /**
     * View Agent Details with Payout Requests
     */
    public function viewAgent($id)
    {
        $this->requireAdminAccess();

        $agent = $this->agentModel->getAgentById($id);

        if (!$agent) {
            $_SESSION['error'] = 'Agent not found.';
            $this->redirect('/admin/agents');
            return;
        }

        // Get agent statistics
        $stats = $this->agentModel->getAgentDashboardStats($id);

        // Get commissions
        $commissions = $this->agentModel->getAgentCommissions($id);

        // Get payout requests for this agent
        $payoutRequests = $this->payoutRequestModel->getAgentPayouts($id);

        // Get available balance
        $availableBalance = $this->payoutRequestModel->getAvailableBalance($id);

        // Get recent members
        $recentMembers = $this->memberModel->getMembersByAgent($id);

        $data = [
            'title' => 'Agent Details - ' . $agent['agent_number'],
            'agent' => $agent,
            'stats' => $stats,
            'commissions' => $commissions,
            'payout_requests' => $payoutRequests,
            'available_balance' => $availableBalance,
            'recent_members' => $recentMembers
        ];

        $this->view('admin.agent-details', $data);
    }

    /**
     * Get dashboard alerts for urgent notifications
     */
    private function getDashboardAlerts()

    {
        $alerts = [];

        try {
            $db = Database::getInstance();

            // Check for new claims submitted in the last 24 hours
            $newClaims = $db->fetch("
                SELECT COUNT(*) as count
                FROM claims
                WHERE status = 'submitted'
                AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
            ");

            if ($newClaims && $newClaims['count'] > 0) {
                $alerts[] = [
                    'type' => 'warning',
                    'icon' => 'fas fa-file-medical',
                    'title' => 'New Claims Submitted',
                    'message' => $newClaims['count'] . ' new claim(s) submitted in the last 24 hours requiring review.',
                    'action_url' => '/admin/claims',
                    'action_text' => 'Review Claims',
                    'priority' => 'high'
                ];
            }

            // Check for pending claims older than 7 days
            $oldPendingClaims = $db->fetch("
                SELECT COUNT(*) as count
                FROM claims
                WHERE status = 'submitted'
                AND created_at < DATE_SUB(NOW(), INTERVAL 7 DAY)
            ");

            if ($oldPendingClaims && $oldPendingClaims['count'] > 0) {
                $alerts[] = [
                    'type' => 'danger',
                    'icon' => 'fas fa-exclamation-triangle',
                    'title' => 'Overdue Claims',
                    'message' => $oldPendingClaims['count'] . ' claim(s) have been pending for more than 7 days.',
                    'action_url' => '/admin/claims?status=submitted',
                    'action_text' => 'Process Now',
                    'priority' => 'high'
                ];
            }

            // Check for members with overdue payments
            $overduePayments = $db->fetch("
                SELECT COUNT(*) as count
                FROM members m
                LEFT JOIN (
                    SELECT member_id, MAX(payment_date) as last_payment_date
                    FROM payments
                    WHERE status = 'completed'
                    GROUP BY member_id
                ) p ON m.id = p.member_id
                WHERE m.status = 'active'
                AND (
                    p.last_payment_date IS NULL
                    OR p.last_payment_date < DATE_SUB(NOW(), INTERVAL 30 DAY)
                )
            ");

            if ($overduePayments && $overduePayments['count'] > 0) {
                $alerts[] = [
                    'type' => 'info',
                    'icon' => 'fas fa-clock',
                    'title' => 'Overdue Payments',
                    'message' => $overduePayments['count'] . ' active members have overdue payments.',
                    'action_url' => '/admin/members?status=active',
                    'action_text' => 'View Members',
                    'priority' => 'medium'
                ];
            }

            // Check for low agent commissions
            $lowCommissionAgents = $db->fetch("
                SELECT COUNT(*) as count
                FROM agents a
                LEFT JOIN (
                    SELECT agent_id, SUM(amount) as total_commission
                    FROM agent_commissions
                    WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                    GROUP BY agent_id
                ) ac ON a.id = ac.agent_id
                WHERE a.status = 'active'
                AND (ac.total_commission IS NULL OR ac.total_commission < 1000)
            ");

            if ($lowCommissionAgents && $lowCommissionAgents['count'] > 0) {
                $alerts[] = [
                    'type' => 'info',
                    'icon' => 'fas fa-chart-line',
                    'title' => 'Low Agent Performance',
                    'message' => $lowCommissionAgents['count'] . ' active agents have low commission earnings this month.',
                    'action_url' => '/admin/agents',
                    'action_text' => 'View Agents',
                    'priority' => 'low'
                ];
            }

            // Check for pending plan upgrade requests
            $pendingUpgrades = $db->fetch("
                SELECT COUNT(*) as count
                FROM plan_upgrade_requests
                WHERE status IN ('pending', 'payment_initiated')
            ");

            if ($pendingUpgrades && $pendingUpgrades['count'] > 0) {
                $alerts[] = [
                    'type' => 'info',
                    'icon' => 'fas fa-level-up-alt',
                    'title' => 'Plan Upgrade Requests',
                    'message' => $pendingUpgrades['count'] . ' plan upgrade request(s) awaiting review.',
                    'action_url' => '/admin/plan-upgrades',
                    'action_text' => 'Review Upgrades',
                    'priority' => 'medium'
                ];
            }

            // Check for commission payouts pending processing
            $pendingPayouts = $db->fetch("
                SELECT COUNT(*) as count
                FROM agent_commissions
                WHERE status IN ('pending', 'approved')
            ");

            if ($pendingPayouts && $pendingPayouts['count'] > 0) {
                $alerts[] = [
                    'type' => 'warning',
                    'icon' => 'fas fa-money-bill-wave',
                    'title' => 'Commission Payout Requests',
                    'message' => $pendingPayouts['count'] . ' commission payout(s) awaiting processing.',
                    'action_url' => '/admin/commissions',
                    'action_text' => 'Review Payouts',
                    'priority' => 'high'
                ];
            }

        } catch (Exception $e) {
            error_log('Failed to fetch dashboard alerts: ' . $e->getMessage());
        }

        return $alerts;
    }

    /**
     * Get recent activities for dashboard
     */
    private function getRecentActivities($limit = 5)
    {
        try {
            $db = Database::getInstance();
            $query = "
                SELECT
                    'member_registration' as type,
                    CONCAT(u.first_name, ' ', u.last_name) as title,
                    'New member registered' as description,
                    u.created_at as activity_time,
                    m.id as reference_id
                FROM users u
                JOIN members m ON u.id = m.user_id
                WHERE u.role = 'member'
                UNION ALL
                SELECT
                    'payment' as type,
                    CONCAT('KES ', p.amount) as title,
                    CONCAT('Payment received from ', COALESCE(u.first_name, 'Unknown')) as description,
                    p.payment_date as activity_time,
                    p.id as reference_id
                FROM payments p
                LEFT JOIN members m ON p.member_id = m.id
                LEFT JOIN users u ON m.user_id = u.id
                WHERE p.status = 'completed'
                UNION ALL
                SELECT
                    'claim' as type,
                    CONCAT('Claim #', c.id) as title,
                    CONCAT('Claim submitted for ', COALESCE(c.deceased_name, 'Unknown')) as description,
                    c.created_at as activity_time,
                    c.id as reference_id
                FROM claims c
                ORDER BY activity_time DESC
                LIMIT ?
            ";

            $result = $db->query($query, [$limit]);
            return $result ? $result->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (Exception $e) {
            error_log('Failed to fetch recent activities: ' . $e->getMessage());
            return [];
        }
    }
    public function serviceProviders()
    {
        $this->requireAdminAccess();
        $this->generateCsrfToken();
        require_once __DIR__ . '/../models/ServiceProvider.php';
        $providers = []; $providerError = null;
        try { $providers = (new ServiceProvider())->directory(); }
        catch (Throwable $e) { $providerError = 'Service providers are unavailable. Apply migration 026 after migration 025.'; }
        $this->view('admin.service-providers', ['providers'=>$providers, 'providerError'=>$providerError]);
    }

    public function saveServiceProvider()
    {
        $this->requireAdminAccess();
        require_once __DIR__ . '/../models/ServiceProvider.php';
        $connection = $this->db->getConnection();
        try {
            $this->validateCsrf();
            $connection->beginTransaction();
            $remove = ($_POST['decision'] ?? '') === 'remove';
            (new ServiceProvider())->saveProvider((int)($_POST['provider_id'] ?? 0), $_POST, (int)$_SESSION['user_id'], $remove);
            $connection->commit();
            unset($_SESSION['provider_form']);
            $_SESSION['success'] = $remove ? 'Provider removed from selection. Unsent messages for this provider were discarded.' : 'Service provider saved.';
        } catch (Throwable $e) {
            if ($connection->inTransaction()) $connection->rollBack();
            $_SESSION['provider_form'] = $_POST;
            $_SESSION['error'] = $e instanceof RuntimeException ? $e->getMessage() : 'The provider could not be saved. Check the details and try again.';
        }
        $this->redirect('/admin/service-providers');
    }

    public function claimProviderAction()
    {
        $this->requireAdminAccess();
        require_once __DIR__ . '/../models/ServiceProvider.php';
        $type = (string)($_POST['case_type'] ?? '');
        $caseId = (int)($_POST['case_id'] ?? 0);
        $stage = (string)($_POST['stage_key'] ?? '');
        $connection = $this->db->getConnection();
        $draftId = null;
        $previousDraftIds = $_SESSION['sms_review_ids'] ?? [];
        unset($_SESSION['error']);
        try {
            $this->validateCsrf();
            $connection->beginTransaction();
            $model = new ServiceProvider();
            $decision = (string)($_POST['decision'] ?? '');
            if ($decision === 'notify') {
                $draftId = $model->contact($type, $caseId, $stage, (int)$_SESSION['user_id']);
            } elseif (in_array($decision, ['assign', 'remove'], true)) {
                $providerId = $decision === 'remove' ? 0 : (int)($_POST['provider_id'] ?? 0);
                if ($decision === 'assign' && !$providerId) throw new RuntimeException('Select a provider first.');
                $model->assign($type, $caseId, $stage, $providerId, (int)$_SESSION['user_id']);
            } else throw new RuntimeException('Choose a provider action.');
            $connection->commit();
            $_SESSION['success'] = $draftId ? 'Provider SMS ready to edit and review. No SMS has been sent.' : ($decision === 'remove' ? 'Provider removed from this stage. Its unsent draft was discarded.' : 'Provider assigned to this stage. No SMS has been sent.');
        } catch (Throwable $e) {
            if ($connection->inTransaction()) $connection->rollBack();
            unset($_SESSION['sms_feedback_target'], $_SESSION['info']);
            $_SESSION['sms_review_ids'] = $previousDraftIds;
            if (!headers_sent()) header_remove('X-Shena-Sms-Review');
            $_SESSION['error'] = $e instanceof RuntimeException ? $e->getMessage() : 'The provider action could not be saved. Nothing new was sent.';
        }
        if ($draftId && !isset($_SESSION['error'])) {
            $_SESSION['sms_feedback_target'] = '#sms-review-' . $draftId;
            $_SESSION['sms_review_return'] = $type === 'funeral' ? '/admin/claims/track/' . $caseId : '/admin/inpatient-requests/view/' . $caseId;
            $this->redirect('/sms-review?draft=' . $draftId);
        }
        $this->redirect($type === 'funeral' && $caseId > 0 ? '/admin/claims/track/' . $caseId : '/admin/inpatient-requests/view/' . $caseId);
    }

}
?>
