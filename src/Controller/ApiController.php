<?php 
namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

use App\Repository\SmsRepository;
use App\Entity\CompanyEntity;


#[Route(path: '/api/v1')]
class ApiController extends AbstractController
{
    #[Route('/sms-tomorrow', name: 'api_sms_tomorrow', methods: ['GET'])]
    public function getTomorrowSchedule(Request $request, SmsRepository $smsRepository, EntityManagerInterface $em): JsonResponse
    {
        $senderNo = $request->query->get('sender_no');
        if (!$senderNo) {
            return new JsonResponse(['status' => 'error', 'message' => 'sender_no required'], 400);
        }

        $tomorrow = new \DateTime('tomorrow');
        $dateStr = $tomorrow->format('Y-m-d');
        $startStr = $dateStr . 'T00:00:00';
        $endStr = $dateStr . 'T23:59:59';

        $queryBuilder = $smsRepository->createQueryBuilder('s')
            ->leftJoin(\App\Entity\CompanyEntity::class, 'c', 'WITH', 'TRIM(s.companyName) = TRIM(c.code)')
            ->where('s.dateReturn >= :start')
            ->andWhere('s.dateReturn <= :end')
            ->andWhere('s.status = :status')
            ->andWhere('(c.id IS NULL OR c.isSmsOnTheDay = :isOnDay)')
            ->setParameter('start', $startStr)
            ->setParameter('end', $endStr)
            ->setParameter('status', 'QUEUED')
            ->setParameter('isOnDay', false) 
            ->orderBy('s.id', 'ASC')
            ->setMaxResults(50);

        $smsRecords = $queryBuilder->getQuery()->getResult();

        if (empty($smsRecords)) {
            return new JsonResponse(['status' => 'success', 'total' => 0, 'data' => []]);
        }

        $output = [];
        foreach ($smsRecords as $sms) {
            $sms->setStatus('SENDING');
            $sms->setSenderNo($senderNo);
            $sms->setSendingAttempt(($sms->getSendingAttempt() ?? 0) + 1);

            $output[] = [
                'id' => $sms->getId(),
                'company' => $sms->getCompanyName(),
                'client' => $sms->getClientName(),
                'phone' => $sms->getClientNo(),
                'message' => $sms->getMessage(),
                'time' => $sms->getDateReturn(), 
            ];
        }

        $em->flush();

        return new JsonResponse([
            'status' => 'success',
            'target' => $dateStr,
            'total' => count($output),
            'data' => $output
        ]);
    }

    #[Route('/sms-confirm', name: 'api_sms_confirm', methods: ['POST'])]
    public function confirmSent(Request $request, SmsRepository $smsRepository, EntityManagerInterface $em): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $results = $data['results'] ?? []; 

        var_dump($results);die();
        if (empty($results)) {
            return new JsonResponse(['status' => 'error', 'message' => 'No result data provided'], 400);
        }

        $updatedIds = [];
        foreach ($results as $item) {
            $id = $item['id'] ?? null;
            $status = $item['status'] ?? 'SENT';

            if ($id) {
                $sms = $smsRepository->find($id);
                if ($sms) {
                    $sms->setStatus(strtoupper($status));
                    $sms->setUpdatedAt(new \DateTime()); 
                    $updatedIds[] = $id;
                }
            }
        }

        $em->flush();

        return new JsonResponse([
            'status' => 'success',
            'processed_count' => count($updatedIds),
            'ids' => $updatedIds
        ]);
    }
}
?>